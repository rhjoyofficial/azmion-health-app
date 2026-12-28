// The recording for the doctor (plan-WP-12 decision 24): with a microphone that is played by the test. What was said is never lost by
// a refusal or a dead line, and never leaves the page before "Send" is pressed.
import type { ReloadOptions } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import type { VoiceStep } from '@/types/booking-pages';
import { PAGE, voiceStep } from './test-fixtures';
import {
    lastVisit,
    lineDies,
    serverAnswers,
    serverRefuses,
    visit,
} from './visits';
import { VoiceRecorder } from './voice-recorder';

const stopTrack = vi.fn();
const askMicrophone = vi.fn<() => Promise<MediaStream>>();

class FakeRecorder extends EventTarget {
    static types = ['audio/mp4'];
    static last: FakeRecorder;
    static isTypeSupported = (type: string) =>
        FakeRecorder.types.includes(type);
    state: 'inactive' | 'recording' = 'inactive';
    bytes = 5_000;
    options: MediaRecorderOptions;
    stream: MediaStream;

    constructor(stream: MediaStream, options: MediaRecorderOptions) {
        super();
        this.stream = stream;
        this.options = options;
        FakeRecorder.last = this;
    }

    start() {
        this.state = 'recording';
    }

    stop() {
        this.state = 'inactive';
        this.dispatchEvent(
            Object.assign(new Event('dataavailable'), {
                data: new Blob([new Uint8Array(this.bytes)]),
            }),
        );
        this.dispatchEvent(new Event('stop'));
    }
}

const stored: VoiceStep = {
    ...voiceStep,
    note: {
        url: '/app/bookings/voice-notes/f1?signature=old',
        seconds: 65,
        recordedAt: '2027-01-15T06:02:00Z',
    },
    removeUrl: `${PAGE}/voice-note`,
};

beforeEach(() => {
    visit.mockReset();
    stopTrack.mockReset();
    askMicrophone.mockReset().mockResolvedValue({
        getTracks: () => [{ stop: stopTrack }],
    } as unknown as MediaStream);
    FakeRecorder.types = ['audio/mp4'];
    vi.stubGlobal('MediaRecorder', FakeRecorder);
    Object.defineProperty(navigator, 'mediaDevices', {
        configurable: true,
        value: { getUserMedia: askMicrophone },
    });
    // jsdom plays nothing.
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue();
    vi.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockReturnValue(
        'maybe',
    );
    URL.createObjectURL = vi.fn(() => 'blob:sound');
    URL.revokeObjectURL = vi.fn();
});

afterEach(() => vi.unstubAllGlobals());

const press = (user: ReturnType<typeof userEvent.setup>, name: string) =>
    user.click(screen.getByRole('button', { name }));

async function recordOnce(user: ReturnType<typeof userEvent.setup>) {
    await press(user, 'Start recording');
    await press(user, 'Stop');
}

describe('recording', () => {
    it('records, lets the person listen, and sends only when told to', async () => {
        const user = userEvent.setup();

        renderKit(<VoiceRecorder step={voiceStep} />);
        await press(user, 'Start recording');
        expect(screen.getByRole('status')).toHaveTextContent('Recording');
        expect(FakeRecorder.last.options.mimeType).toBe('audio/mp4');
        await press(user, 'Stop');

        expect(stopTrack).toHaveBeenCalled();
        expect(screen.getByLabelText('Your new recording')).toHaveAttribute(
            'src',
            'blob:sound',
        );
        expect(visit).not.toHaveBeenCalled();

        await press(user, 'Send to the doctor');
        const [url, options] = lastVisit();
        const { recording } = options.data as unknown as { recording: File };

        expect(url).toBe(`${PAGE}/voice-note`);
        expect(options.method).toBe('post');
        expect([recording.size, recording.type]).toEqual([5_000, 'audio/mp4']);
        serverAnswers();
        expect(screen.queryByLabelText('Your new recording')).toBeNull();
    });

    it('stops by itself at the limit', async () => {
        const user = userEvent.setup();
        const now = vi.spyOn(performance, 'now').mockReturnValue(1_000);

        renderKit(<VoiceRecorder step={{ ...voiceStep, maxSeconds: 30 }} />);
        await press(user, 'Start recording');
        now.mockReturnValue(1_000 + 30_100);

        expect(await screen.findByText(/Recorded: 0:30/)).toBeVisible();
    });

    it('keeps the recording when the line dies or the server refuses', async () => {
        const user = userEvent.setup();

        renderKit(<VoiceRecorder step={voiceStep} />);
        await recordOnce(user);
        await press(user, 'Send to the doctor');
        lineDies();
        expect(screen.queryByRole('alert')).toBeNull();
        expect(
            screen.getByText(/still here/).closest('[role="status"]'),
        ).toHaveAttribute('data-tone', 'warning');

        await press(user, 'Send to the doctor');
        serverRefuses({ recording: 'Too long, says the server.' });
        expect(screen.getByRole('alert')).toHaveTextContent(
            'Too long, says the server.',
        );
        expect(screen.getByLabelText('Your new recording')).toBeVisible();
        expect(visit).toHaveBeenCalledTimes(2);
    });

    it('does not send what is larger than the limit', async () => {
        const user = userEvent.setup();

        renderKit(<VoiceRecorder step={voiceStep} />);
        await press(user, 'Start recording');
        FakeRecorder.last.bytes = 3 * 1_048_576 + 1;
        await press(user, 'Stop');
        await press(user, 'Send to the doctor');

        expect(visit).not.toHaveBeenCalled();
        expect(screen.getByRole('alert')).toHaveTextContent('too large');
    });

    it('says what to do without a microphone, and the button is there again', async () => {
        const user = userEvent.setup();

        askMicrophone.mockRejectedValueOnce(
            new DOMException('no', 'NotAllowedError'),
        );
        renderKit(<VoiceRecorder step={voiceStep} />);
        await press(user, 'Start recording');

        expect(screen.getByRole('alert')).toHaveTextContent(
            'write in the form',
        );
        expect(
            screen.getByRole('button', { name: 'Start recording' }),
        ).toBeEnabled();
    });

    it('sends the person to the form when the browser records nothing the server can read', () => {
        FakeRecorder.types = ['audio/webm'];
        renderKit(<VoiceRecorder step={voiceStep} />);

        expect(screen.queryByRole('button')).toBeNull();
        expect(screen.getByText(/write it in the form/)).toBeVisible();
    });

    it('switches the microphone off when the page is left', async () => {
        const user = userEvent.setup();
        const view = renderKit(<VoiceRecorder step={voiceStep} />);

        await press(user, 'Start recording');
        expect(stopTrack).not.toHaveBeenCalled();
        view.unmount();
        expect(stopTrack).toHaveBeenCalled();
    });

    it.each([true, false])(
        'says that an earlier recording has to be made again: %s',
        (earlierGone) => {
            renderKit(<VoiceRecorder step={{ ...voiceStep, earlierGone }} />);

            expect(
                screen.queryAllByText(
                    w('en', 'booking_steps.voice.earlier_gone'),
                ),
            ).toHaveLength(earlierGone ? 1 : 0);
        },
    );

    it('is closed after the consult began', () => {
        renderKit(
            <VoiceRecorder
                step={{ ...stored, uploadUrl: null, removeUrl: null }}
            />,
        );
        expect(
            screen.getAllByRole('button').map((one) => one.textContent),
        ).toEqual(['Listen']);
        expect(
            screen.queryByText(w('en', 'booking_steps.voice.intro')),
        ).toBeNull();
    });
});

describe('the stored recording', () => {
    const sound = () =>
        new Response(new Blob(['sound']), {
            headers: { 'Content-Type': 'audio/mp4' },
        });

    it('plays the whole sound from memory', async () => {
        const user = userEvent.setup();
        const ask = vi.fn().mockResolvedValue(sound());

        vi.stubGlobal('fetch', ask);
        renderKit(<VoiceRecorder step={stored} />);
        expect(ask).not.toHaveBeenCalled();
        await press(user, 'Listen');

        expect(
            await screen.findByLabelText('The recording for the doctor'),
        ).toHaveAttribute('src', 'blob:sound');
        expect(ask).toHaveBeenCalledTimes(1);
    });

    it('asks for a fresh address when the old one ran out', async () => {
        const user = userEvent.setup();
        const ask = vi
            .fn()
            .mockResolvedValueOnce(new Response('', { status: 403 }))
            .mockResolvedValueOnce(sound());
        // oxlint-disable-next-line typescript/unbound-method
        const reload = vi.mocked(router.reload);

        reload.mockReset();
        vi.stubGlobal('fetch', ask);
        renderKit(<VoiceRecorder step={stored} />);
        await press(user, 'Listen');
        await expect.poll(() => reload.mock.calls.length).toBe(1);

        const options = reload.mock.lastCall?.[0] as ReloadOptions;

        act(() => {
            options.onSuccess?.({
                props: {
                    voice: { ...stored, note: { ...stored.note, url: '/new' } },
                },
            } as never);
        });
        await screen.findByLabelText('The recording for the doctor');
        expect(ask.mock.calls.map(([url]) => url as string)).toEqual([
            stored.note?.url,
            '/new',
        ]);
    });

    it('does not play the page of a sign-in as a sound', async () => {
        const user = userEvent.setup();

        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(
                new Response('<html>', {
                    headers: { 'Content-Type': 'text/html' },
                }),
            ),
        );
        // oxlint-disable-next-line typescript/unbound-method
        vi.mocked(router.reload).mockImplementation((options) => {
            options?.onFinish?.({} as never);
        });
        renderKit(<VoiceRecorder step={stored} />);
        await press(user, 'Listen');

        expect(await screen.findByRole('alert')).toHaveTextContent(
            w('en', 'booking.sound.expired'),
        );
    });

    it('says that this phone cannot play it, instead of silence', async () => {
        const user = userEvent.setup();

        vi.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockReturnValue('');
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(sound()));
        renderKit(<VoiceRecorder step={stored} />);
        await press(user, 'Listen');

        expect(await screen.findByRole('alert')).toHaveTextContent(
            w('en', 'booking.sound.unplayable'),
        );
        expect(
            screen.getByRole('button', { name: 'Remove the recording' }),
        ).toBeEnabled();
    });

    it('asks before it removes', async () => {
        const user = userEvent.setup();

        renderKit(<VoiceRecorder step={stored} />);
        await press(user, 'Remove the recording');
        expect(visit).not.toHaveBeenCalled();

        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Remove the recording',
            }),
        );
        expect(lastVisit()).toMatchObject([
            `${PAGE}/voice-note`,
            { method: 'delete' },
        ]);
    });
});
