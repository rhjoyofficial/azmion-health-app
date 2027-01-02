// What a page of a call knows and does, without a word or a button: the state of the server, the place in the room, the devices, and
// the way back after a break. Both pages use it through kit/call/room.ts.
//
// Three things it never decides: whether the two may hear each other (`state.room.hearsSince`), whether somebody is there
// (`state.people`), and whether the call is over (`state.isOver`). The server says them; this file asks and follows.
import { requestJson } from '@/kit/admin/request-json';
import type { JsonResult } from '@/kit/admin/request-json';
import { talksInACall } from '@/lib/page-activity';
import type {
    CallDoctorAnswer,
    CallPage,
    CallPlace,
    CallState,
    CallTriedReason,
} from '@/types/calls-pages';
import type {
    CallLine,
    Devices,
    Fault,
    Goodbye,
    LineView,
    Picture,
} from './line';

type LineFile = typeof import('./line');

export type Phase =
    /** Not in the room. */
    | 'outside'
    /** Asking for a place, or opening the line. */
    | 'entering'
    | 'inside'
    /** The line broke; the page tries to come back by itself. */
    | 'coming_back';

/** Why something did not work. `words`: a sentence of the server; else the page has one for the code. */
export type Problem = {
    code:
        | 'no_line'
        | 'no_room'
        | 'other_device'
        | 'lost'
        | 'refused'
        | 'failed';
    words: string | null;
};

export type Mine = {
    /** Asking the browser for the microphone and the camera. */
    isOpening: boolean;
    hasSound: boolean;
    soundFault: Fault | null;
    soundOn: boolean;
    picture: Picture | null;
    pictureFault: Fault | null;
    pictureOn: boolean;
    facing: 'user' | 'environment';
};

export type CallView = {
    state: CallState;
    phase: Phase;
    problem: Problem | null;
    mine: Mine;
    line: LineView | null;
    /** A write of the doctor or an answer to the bell is on its way. */
    isBusy: boolean;
    /** The server knows this consult no more for this login: another doctor has the patient, or the right was taken back. */
    isShut: boolean;
};

const ASK_EVERY_MS = 10_000;
/** Both are there and the doctor has started: only the last look of the server is missing. Nobody should sit in silence for it. */
const ASK_AT_THE_GATE_MS = 1_500;
/** Pauses between two tries to come back; the last one is used again and again. */
const COME_BACK_MS = [0, 1500, 3000, 5000];
/** After so many tries somebody has to press the button: the phone may lie in a tunnel for an hour. */
const COME_BACK_TRIES = 30;
/** So long a new place waits for the answer to the "Leave" before it. */
const LEAVE_WAIT_MS = 5000;

const NOTHING_OPEN: Mine = {
    isOpening: false,
    hasSound: false,
    soundFault: null,
    soundOn: true,
    picture: null,
    pictureFault: null,
    pictureOn: true,
    facing: 'user',
};

export class CallRoomStore {
    private view: CallView;
    private readonly listeners = new Set<() => void>();
    private readonly devices: Devices = {
        sound: null,
        picture: null,
        soundOn: true,
        pictureOn: true,
    };
    private file: Promise<LineFile> | null = null;
    private line: CallLine | null = null;
    private place: CallPlace | null = null;
    /** The person has pressed "Join" and has not left: a new room is entered without a new tap. */
    private wantsIn = false;
    private tries = 0;
    private timer = 0;
    private gateTimer = 0;
    private opening: Promise<boolean> | null = null;
    /** Goes up whenever all devices are shut: whatever the browser gives to an older number comes too late. */
    private devicesTurn = 0;
    /** The same for the camera alone: the newest question counts. */
    private cameraTurn = 0;
    private camerasOpening = 0;
    private enterTurn = 0;
    private comeBackTimer = 0;
    private leaving: Promise<unknown> = Promise.resolve();
    private asked = 0;
    private answered = 0;
    private isOpen = false;

    constructor(
        private readonly page: Pick<CallPage, 'urls' | 'media' | 'consult'>,
        state: CallState,
    ) {
        this.view = {
            state,
            phase: 'outside',
            problem: null,
            mine: {
                ...NOTHING_OPEN,
                pictureOn:
                    page.consult.mode === 'video' &&
                    page.media.startsWithPicture,
            },
            line: null,
            isBusy: false,
            isShut: false,
        };
    }

    // ------------------------------------------------------------ For React

    subscribe = (listener: () => void): (() => void) => {
        this.listeners.add(listener);

        return () => this.listeners.delete(listener);
    };

    snapshot = (): CallView => this.view;

    /** The page stands: ask every 10 seconds. The answer ends everything, also the devices. */
    start = (): (() => void) => {
        this.isOpen = true;
        this.timer = window.setInterval(() => void this.ask(), ASK_EVERY_MS);
        const seen = () => {
            if (!document.hidden) {
                void this.ask();
            }
        };
        document.addEventListener('visibilitychange', seen);

        return () => {
            this.isOpen = false;
            window.clearInterval(this.timer);
            window.clearTimeout(this.gateTimer);
            document.removeEventListener('visibilitychange', seen);
            this.wantsIn = false;
            void this.closeLine();
            this.closeDevices();
        };
    };

    // ------------------------------------------------------------ The state

    ask = async (): Promise<void> => {
        if (
            this.view.isShut ||
            (this.view.state.isOver &&
                this.view.phase === 'outside' &&
                this.view.state.doctor?.question == null)
        ) {
            return;
        }
        const turn = ++this.asked;
        const isIn = this.view.phase === 'inside';
        const answer = await requestJson<CallState>(this.page.urls.state, {
            method: 'GET',
            headers: isIn ? {} : { 'X-Dorodi-Poll': '1' },
        });

        if (answer.status === 404 && this.isOpen) {
            this.shut();

            return;
        }

        // Dropped only when a later question was answered first. One that is still on its way takes nothing from this answer: on a slow
        // line there is always one.
        if (!answer.ok || turn < this.answered || !this.isOpen) {
            return;
        }
        this.answered = turn;

        if (isIn) {
            talksInACall();
        }
        this.take(answer.data);
    };

    private take(state: CallState): void {
        // Two answers can cross on the way: the clock of the server says which is newer.
        if (Date.parse(state.now) < Date.parse(this.view.state.now)) {
            return;
        }
        this.set({ state });
        this.follow();
        window.clearTimeout(this.gateTimer);

        if (state.waitsFor === 'gate' && this.view.phase === 'inside') {
            this.gateTimer = window.setTimeout(
                () => void this.ask(),
                ASK_AT_THE_GATE_MS,
            );
        }
    }

    /** Nothing of the patient stays on the page, and no light of a camera. */
    private shut(): void {
        this.wantsIn = false;
        this.goOutside(null);
        this.closeDevices();
        this.set({ isShut: true });
    }

    /** The room follows what the server says. */
    private follow(): void {
        const { room, isOver } = this.view.state;

        if (isOver) {
            // Nobody is seen or heard after the end, and no light of a camera stays on beside "the call is over".
            this.wantsIn = false;

            if (this.view.phase !== 'outside') {
                this.goOutside(null);
            }
            this.closeDevices();

            return;
        }

        if (this.place === null || this.view.phase === 'entering') {
            return;
        }

        if (room === null) {
            // Nobody is there any more: no light of a camera stays on while the doctor answers. A new call asks for it again.
            this.wantsIn = false;
            this.goOutside(null);
            this.closeDevices();

            return;
        }

        if (room.id !== this.place.session) {
            // A new room: the doctor called again, or the call server lost its memory.
            if (this.wantsIn) {
                void this.enter(false);
            }

            return;
        }
        this.line?.hear(room.hearsSince !== null);
    }

    // ------------------------------------------------------------ The devices

    /** From a tap. Without a picture one can still talk; without a sound one cannot. */
    openDevices = (): Promise<boolean> => {
        // "Join" right after "Check": the browser still asks, and the second press waits for the same answer.
        if (this.opening === null) {
            const opening = this.openThem().finally(() => {
                if (this.opening === opening) {
                    this.opening = null;
                }
            });
            this.opening = opening;
        }

        return this.opening;
    };

    private async openThem(): Promise<boolean> {
        const turn = this.devicesTurn;
        this.mine({ isOpening: true, soundFault: null, pictureFault: null });

        if (typeof navigator.mediaDevices?.getUserMedia !== 'function') {
            this.mine({
                isOpening: false,
                soundFault: 'no_browser',
                pictureFault: 'no_browser',
            });
            this.tell('no_browser');

            return false;
        }
        const file = await this.load();

        if (turn !== this.devicesTurn) {
            return false;
        }

        if (file === null) {
            this.mine({ isOpening: false });
            this.set({ problem: { code: 'no_line', words: null } });

            return false;
        }

        if (this.devices.sound === null) {
            await this.openMicrophone(file, turn);
        }

        if (
            turn === this.devicesTurn &&
            this.page.consult.mode === 'video' &&
            this.view.mine.pictureOn
        ) {
            await this.openCamera(file);
        }

        if (turn !== this.devicesTurn) {
            return false;
        }
        this.mine({ isOpening: false, hasSound: this.devices.sound !== null });

        return this.devices.sound !== null;
    }

    private async openMicrophone(file: LineFile, turn: number): Promise<void> {
        try {
            const track = await file.openMicrophone();

            // The switch may have been pressed while the browser still asked: the microphone obeys before anybody can use it.
            for (let isOn = true; isOn !== this.view.mine.soundOn;) {
                isOn = this.view.mine.soundOn;
                await (isOn ? track.unmute() : track.mute());
            }

            if (turn !== this.devicesTurn) {
                track.stop();

                return;
            }
            this.devices.sound = track;
        } catch (error) {
            if (turn === this.devicesTurn) {
                this.mine({ soundFault: file.faultOf(error) });
                this.tell('no_microphone');
            }
        }
    }

    /**
     * What the browser gives late may not be wanted any more: the picture was switched off, the page or the call was left, or the other
     * camera was asked for. Then it is stopped at once and nobody ever sees it.
     */
    private async openCamera(file: LineFile): Promise<void> {
        if (this.devices.picture !== null) {
            return;
        }
        this.cameraTurn += 1;
        this.camerasOpening += 1;
        const turn = this.cameraTurn;

        try {
            const track = await file.openCamera(
                this.page.media,
                this.view.mine.facing,
            );

            if (turn !== this.cameraTurn) {
                track.stop();

                return;
            }
            this.devices.picture = track;
            this.mine({ picture: file.drawable(track), pictureFault: null });

            // In the middle of a call; else the line takes it when it opens.
            await this.line?.addPicture(track);
        } catch (error) {
            if (turn === this.cameraTurn) {
                this.mine({
                    pictureFault: file.faultOf(error),
                    pictureOn: false,
                });
            }
        } finally {
            this.camerasOpening -= 1;
        }
    }

    setSound = async (isOn: boolean): Promise<void> => {
        this.mine({ soundOn: isOn });
        await (this.line !== null
            ? this.line.microphone(isOn)
            : isOn
              ? this.devices.sound?.unmute()
              : this.devices.sound?.mute());
    };

    setPicture = async (isOn: boolean): Promise<void> => {
        this.mine({ pictureOn: isOn });
        const turn = this.devicesTurn;

        if (!isOn) {
            this.cameraTurn += 1;
        }

        if (this.devices.picture !== null) {
            await (this.line !== null
                ? this.line.camera(isOn)
                : isOn
                  ? this.devices.picture.unmute()
                  : this.devices.picture.mute());

            return;
        }
        const file = isOn ? await this.load() : null;

        // The first press of all also waits for a file: the switch may stand on off again, or the page may be left.
        if (
            file !== null &&
            turn === this.devicesTurn &&
            this.view.mine.pictureOn
        ) {
            await this.openCamera(file);
        }
    };

    turnCamera = async (): Promise<void> => {
        const facing =
            this.view.mine.facing === 'user' ? 'environment' : 'user';

        const { picture } = this.devices;

        if (this.line === null || picture === null) {
            await this.reopenCamera(facing);

            return;
        }

        try {
            await this.line.turn(facing);
            this.mine({ facing });
        } catch {
            // A device with one camera keeps the one it has.
        }

        // The other camera came on after the switch or the page was shut.
        if (this.devices.picture !== picture || !this.view.mine.pictureOn) {
            picture.stop();
        }
    };

    private async reopenCamera(facing: 'user' | 'environment'): Promise<void> {
        const turn = this.devicesTurn;
        const file = await this.load();

        if (
            file === null ||
            turn !== this.devicesTurn ||
            !this.view.mine.pictureOn ||
            (this.devices.picture === null && this.camerasOpening === 0)
        ) {
            return;
        }
        this.devices.picture?.stop();
        this.devices.picture = null;
        this.mine({ facing, picture: null });
        await this.openCamera(file);
    }

    private closeDevices(): void {
        this.devicesTurn += 1;
        this.cameraTurn += 1;
        this.opening = null;
        this.devices.sound?.stop();
        this.devices.picture?.stop();
        this.devices.sound = null;
        this.devices.picture = null;
        this.mine({ ...NOTHING_OPEN, pictureOn: this.view.mine.pictureOn });
    }

    // ------------------------------------------------------------ In and out

    /** From a tap: it also lets the browser play sound. */
    join = async (takeOver = false): Promise<void> => {
        if (this.view.phase !== 'outside') {
            return;
        }
        this.set({ phase: 'entering', problem: null });
        const turn = this.devicesTurn;
        const hasSound = await this.openDevices();

        // Left while the browser still asked: a later press has a turn of its own.
        if (turn !== this.devicesTurn) {
            return;
        }

        if (!hasSound) {
            this.set({ phase: 'outside' });

            return;
        }
        this.wantsIn = true;
        this.tries = 0;
        await this.enter(takeOver);
    };

    leave = async (): Promise<void> => {
        this.wantsIn = false;
        window.clearTimeout(this.comeBackTimer);
        this.goOutside(null);
        this.closeDevices();
        this.leaving = requestJson(this.page.urls.leave);
        await this.leaving;
        await this.ask();
    };

    startSound = (): void => void this.line?.startSound();

    takePictures = (): void => this.line?.takePictures();

    /** One's own picture after a weak time. */
    sendPicture = (): Promise<void> => this.setPicture(true);

    private async enter(takeOver: boolean): Promise<void> {
        window.clearTimeout(this.comeBackTimer);
        this.enterTurn += 1;
        const turn = this.enterTurn;
        const isBack = this.view.phase === 'coming_back';
        this.set({ phase: isBack ? 'coming_back' : 'entering' });
        await this.closeLine();
        // The place keeps its name, so a "Leave" that arrives late would throw out the one who has just come back.
        await Promise.race([
            this.leaving,
            new Promise((done) => window.setTimeout(done, LEAVE_WAIT_MS)),
        ]);

        if (!this.wantsIn || !this.isOpen || turn !== this.enterTurn) {
            return;
        }
        const [answer, file] = await Promise.all([
            requestJson<CallPlace>(this.page.urls.token, {
                body: takeOver || isBack ? { take_over: true } : {},
            }),
            this.load(),
        ]);

        if (!this.wantsIn || !this.isOpen || turn !== this.enterTurn) {
            return;
        }

        if (!answer.ok) {
            this.refused(answer);

            return;
        }

        if (file === null) {
            this.tryAgain('no_line');

            return;
        }
        this.place = answer.data;
        const line: CallLine = new file.CallLine(
            this.page.media,
            this.devices,
            {
                change: (view) =>
                    this.line === line && this.set({ line: view }),
                published: () => void this.published(),
                // Nobody waits for the next question while the other one already talks.
                allowed: () => void this.ask(),
                gone: (why) => this.line === line && this.gone(why),
                minute: (numbers) => void this.countMinute(numbers),
            },
        );
        this.line = line;

        try {
            await line.open(answer.data.url, answer.data.token);
        } catch {
            if (this.line === line) {
                this.tell('no_network');
                this.tryAgain('no_room');
            }

            return;
        }

        if (this.line !== line || !this.wantsIn) {
            return;
        }
        this.tries = 0;
        this.set({ phase: 'inside', problem: null });
        const { room } = this.view.state;

        // Back in a call whose gate is open: the page knew that before it came in.
        if (room?.id === answer.data.session && room.hearsSince !== null) {
            line.hear(true);
        }
        await this.published();
    }

    private refused(
        answer: Extract<JsonResult<CallPlace>, { ok: false }>,
    ): void {
        // Its own tries may use up the places of a minute (429): that ends no way back, only a press of a person.
        const isOwnHaste =
            answer.status === 429 && this.view.phase === 'coming_back';

        if (answer.status === 0 || answer.status >= 500 || isOwnHaste) {
            this.tryAgain('no_line', answer.message);

            return;
        }
        this.wantsIn = false;
        this.goOutside({
            code: answer.code === 'other_device' ? 'other_device' : 'refused',
            words: answer.message,
        });
        void this.ask();
    }

    private gone(why: Goodbye): void {
        this.line = null;
        this.set({ line: null });

        if (why === 'other_device') {
            this.wantsIn = false;
            this.goOutside({ code: 'other_device', words: null });

            return;
        }

        if (why === 'lost') {
            this.tryAgain('lost');

            return;
        }
        // Taken out: the state says whether it is over, or whether a new room stands open.
        this.place = null;
        this.set({ phase: 'coming_back' });
        void this.ask().then(() => {
            const { room, isOver, me } = this.view.state;

            if (
                this.wantsIn &&
                !isOver &&
                room !== null &&
                me?.takenOut !== 'right_lost'
            ) {
                this.tryAgain('lost');
            } else {
                this.wantsIn = false;
                this.goOutside(null);
                this.closeDevices();
            }
        });
    }

    private tryAgain(code: Problem['code'], words: string | null = null): void {
        if (!this.wantsIn) {
            return;
        }

        if (this.tries >= COME_BACK_TRIES) {
            this.wantsIn = false;
            this.goOutside({ code, words });

            return;
        }
        const pause =
            COME_BACK_MS[Math.min(this.tries, COME_BACK_MS.length - 1)];
        this.tries += 1;
        this.set({ phase: 'coming_back', problem: { code, words } });
        this.comeBackTimer = window.setTimeout(
            () => void this.enter(true),
            pause,
        );
    }

    private goOutside(problem: Problem | null): void {
        window.clearTimeout(this.comeBackTimer);
        this.place = null;
        void this.closeLine();
        this.set({ phase: 'outside', problem, line: null });
    }

    private async closeLine(): Promise<void> {
        const { line } = this;
        this.line = null;
        await line?.close();
    }

    private async published(): Promise<void> {
        await requestJson(this.page.urls.published);
        await this.ask();
    }

    private async countMinute(
        numbers: Parameters<
            ConstructorParameters<LineFile['CallLine']>[2]['minute']
        >[0],
    ): Promise<void> {
        const at = new Date(Date.parse(this.view.state.now));
        at.setUTCSeconds(0, 0);
        await requestJson(this.page.urls.numbers, {
            body: { minute: at.toISOString(), ...numbers },
        });
    }

    /** "I wanted to come in and could not": nobody pays for it (decision 11). */
    private tell(reason: CallTriedReason): void {
        void requestJson(this.page.urls.tried, { body: { reason } });
    }

    private load(): Promise<LineFile | null> {
        this.file ??= import('./line');

        return this.file.catch(() => {
            // The file did not arrive: the next tap asks for it again.
            this.file = null;

            return null;
        });
    }

    // ------------------------------------------------------------ Writes

    /** "I am coming": the bell stops everywhere, and this browser goes in. */
    answerBell = async (): Promise<void> => {
        if (this.page.urls.ringAnswer !== null) {
            void requestJson(this.page.urls.ringAnswer);
        }
        await this.join();
    };

    declineBell = async (): Promise<void> => {
        if (this.page.urls.ringDecline !== null) {
            await requestJson(this.page.urls.ringDecline);
            await this.ask();
        }
    };

    /** A write of the doctor. The answer brings the new state, so nothing is asked twice. */
    act = async (
        url: string | null,
        {
            method = 'POST',
            body,
            headers,
        }: {
            method?: 'POST' | 'PUT';
            body?: Record<string, unknown>;
            headers?: Record<string, string>;
        } = {},
    ): Promise<JsonResult<CallDoctorAnswer> | null> => {
        if (url === null || this.view.isBusy) {
            return null;
        }
        this.set({ isBusy: true, problem: null });
        const answer = await requestJson<CallDoctorAnswer>(url, {
            method,
            body,
            headers,
        });
        this.set({ isBusy: false });

        if (answer.ok) {
            this.take(answer.data.state);
        } else {
            this.set({
                problem: {
                    code:
                        answer.status === 0
                            ? 'no_line'
                            : answer.code === null
                              ? 'failed'
                              : 'refused',
                    words: answer.message,
                },
            });
            void this.ask();
        }

        return answer;
    };

    dismissProblem = (): void => this.set({ problem: null });

    // ------------------------------------------------------------

    private mine(change: Partial<Mine>): void {
        const mine = { ...this.view.mine, ...change };
        this.devices.soundOn = mine.soundOn;
        this.devices.pictureOn = mine.pictureOn;
        this.set({ mine });
    }

    private set(change: Partial<CallView>): void {
        this.view = { ...this.view, ...change };
        this.listeners.forEach((listener) => listener());
    }
}
