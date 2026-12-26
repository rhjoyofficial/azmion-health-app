// "Pay" is one press, and a press is a WISH (WALK-W12A-3, finding 1). Before the payment goes out, typed words are saved and a
// recording is sent, and on a slow line there is time to change one's mind. So the wish is asked right before EVERY step, the payment
// itself included, and it ends for good with the first thing the person does or the page has to ask: only a new press on "Pay" pays.
//
// The rule is turned round on purpose. Nobody has to remember to end the wish: EVERY press on a link or a button, every typed
// letter, "Back", every other visit and every open window ends it, also those of a part that is written later.
//
// This file is the only way to the payment: only `sendPayment` knows the address, it takes a wish, and only `press` can make one
// (pay-desk.test.ts reads the source and lists every caller).
import { router } from '@inertiajs/react';
import {
    useCallback,
    useEffect,
    useEffectEvent,
    useRef,
    useState,
} from 'react';
import { onBackButton } from '@/lib/back-button';
import type { BookingStepsPage } from '@/types/booking-pages';
import { useLeaveGuard, useUnsaved } from './leave-guard';
import { useSend } from './use-send';
import type { Lost } from './use-send';

type How = 'paid' | 'failed' | 'go';

/** Not exported as a value: nobody else can make one. */
class PayWish {
    constructor(readonly how: How) {}
}

/** Why a wish ended: the person did something else, or the words or the recording could not be saved. */
export type Ended = 'stopped' | 'words' | 'recording';

/** What a step says when it has its answer. */
export type StepAnswer = {
    /** `isElsewhere`: the answer was another page, so this booking does not wait for a payment any more. */
    next: (isElsewhere: boolean) => void;
    failed: () => void;
    /** Another press took its place. */
    dropped: () => void;
};

/** Something that has to be safe before the payment. */
export type PayStep = {
    fails: Exclude<Ended, 'stopped'>;
    run: (answer: StepAnswer) => void;
};

export type PayDesk = {
    /** `saving`: a wish lives. `paying`: the payment is on its way, and nobody can take it back. */
    phase: 'idle' | 'saving' | 'paying';
    ended: Ended | null;
    /** The person was told that these words cannot be saved: the next press pays without them. Typing takes that back. */
    knowsWords: boolean;
    /** A payment went out and nobody knows whether it arrived. No sentence may claim that nothing was paid. */
    doubt: Lost | null;
    errors: Record<string, string>;
    /** The person looked, and this booking still waits for its payment. */
    settle: () => void;
    press: (how: How, steps: PayStep[]) => void;
    stop: () => void;
};

const PRESSABLE =
    'a, button, summary, [role="button"], [role="link"], [role="menuitem"], [role="checkbox"], [role="radio"], [role="switch"]';

const OPEN_WINDOW =
    '[role="dialog"][data-state="open"], [role="alertdialog"][data-state="open"]';

export function usePayDesk(
    { url }: BookingStepsPage['pay'],
    isOver: boolean,
): PayDesk {
    const [phase, setPhase] = useState<PayDesk['phase']>('idle');
    const [ended, setEnded] = useState<Ended | null>(null);
    const [knowsWords, setKnowsWords] = useState(false);
    const [doubt, setDoubt] = useState<Lost | null>(null);
    const { leaveNow, unsaved } = useLeaveGuard();
    const { errors, send } = useSend();
    /** The one wish that lives. */
    const living = useRef<PayWish | null>(null);
    const isPaying = useRef(false);
    /** True while a step starts: its own visit is no other visit. */
    const isStarting = useRef(false);

    useUnsaved('payment', phase === 'paying');

    const end = useCallback((why: Ended) => {
        if (living.current !== null) {
            living.current = null;
            setPhase('idle');
            setEnded(why);

            if (why === 'words') {
                setKnowsWords(true);
            }
        }
    }, []);

    const endNow = useEffectEvent(() => end('stopped'));

    // The time ran out, or a recording began after the press: the phone asked for the microphone, and the answer came late.
    useEffect(() => {
        if (isOver || unsaved.recording) {
            // Both come from outside: a clock and a microphone. Once for each, and only while a wish lives.
            // oxlint-disable-next-line react/set-state-in-effect
            endNow();
        }
    }, [isOver, unsaved.recording]);

    useEffect(() => {
        const stop = () => end('stopped');
        const onPress = ({ target }: Event) => {
            const pressed =
                target instanceof Element ? target.closest(PRESSABLE) : null;

            // The second press of a double press falls on the button that is shut already.
            if (pressed !== null && !pressed.matches(':disabled')) {
                stop();
            }
        };
        const onTyped = () => {
            stop();
            // "Press once more to pay without saving" was said about the words of that moment.
            setKnowsWords(false);
            setEnded((now) => (now === 'words' ? null : now));
        };
        // A window takes the focus when it opens, also one that nobody pressed for and that is shut again before the next step.
        const onFocus = ({ target }: Event) => {
            if (target instanceof Element && target.closest(OPEN_WINDOW)) {
                stop();
            }
        };
        const stopBack = onBackButton(stop);
        const stopVisits = router.on('before', ({ detail: { visit } }) => {
            if (!isStarting.current && !visit.async && !visit.prefetch) {
                stop();
            }
        });

        // The browser asks its own question then, and the person may stay.
        window.addEventListener('beforeunload', stop);
        document.addEventListener('click', onPress, { capture: true });
        document.addEventListener('input', onTyped, { capture: true });
        document.addEventListener('focusin', onFocus, { capture: true });

        return () => {
            stop();
            stopBack();
            stopVisits();
            window.removeEventListener('beforeunload', stop);
            document.removeEventListener('click', onPress, { capture: true });
            document.removeEventListener('input', onTyped, { capture: true });
            document.removeEventListener('focusin', onFocus, { capture: true });
        };
    }, [end]);

    /** Asked right before every step. A window may have opened by itself (the session ends soon). */
    const isAlive = (wish: PayWish) => {
        if (living.current === wish && document.querySelector(OPEN_WINDOW)) {
            end('stopped');
        }

        return living.current === wish;
    };

    const sendPayment = (wish: PayWish) => {
        if (!isAlive(wish) || url === null) {
            return;
        }

        // Used up: one press, one payment.
        living.current = null;

        if (wish.how === 'go') {
            setPhase('idle');
            leaveNow(() => window.location.assign(url));

            return;
        }

        const answered = () => {
            isPaying.current = false;
            setPhase('idle');
        };

        isPaying.current = true;
        setPhase('paying');
        send(
            'post',
            url,
            { practice: wish.how },
            {
                leaves: true,
                onDone: () => {
                    setDoubt(null);
                    answered();
                },
                onRefused: (lost) => {
                    // Refused at the door (429, 419): an earlier payment is as unknown as before.
                    setDoubt((now) =>
                        lost === 'refused'
                            ? null
                            : lost === 'turned_away'
                              ? now
                              : lost,
                    );
                    answered();
                },
                onInterrupted: () => {
                    setDoubt('server');
                    answered();
                },
            },
        );
    };

    const go = (wish: PayWish, steps: PayStep[]) => {
        if (!isAlive(wish)) {
            return;
        }

        const [step, ...later] = steps;

        if (step === undefined) {
            sendPayment(wish);

            return;
        }

        let isAnswered = false;
        /** A step answers once, and only for the wish that asked it. */
        const once = (then: () => void) => {
            if (!isAnswered && living.current === wish) {
                isAnswered = true;
                then();
            }
        };
        const wasStarting = isStarting.current;

        isStarting.current = true;
        step.run({
            next: (isElsewhere) =>
                once(() => {
                    if (isElsewhere) {
                        // It may be over, or paid by somebody of the family.
                        setDoubt('server');
                        end('stopped');
                    } else {
                        go(wish, later);
                    }
                }),
            failed: () => once(() => end(step.fails)),
            dropped: () => once(() => end('stopped')),
        });
        isStarting.current = wasStarting;
    };

    return {
        phase,
        ended,
        knowsWords,
        doubt,
        errors,
        settle: () => setDoubt(null),
        press: (how, steps) => {
            if (isPaying.current || isOver) {
                return;
            }

            const wish = new PayWish(how);

            living.current = wish;
            setEnded(null);
            setPhase('saving');
            go(wish, steps);
        },
        stop: () => end('stopped'),
    };
}
