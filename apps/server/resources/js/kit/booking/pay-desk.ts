// "Pay" is one press, and a press is a WISH (WALK-W12A-3, finding 1). Before the payment goes out, typed words are saved and a
// recording is sent, and on a slow line there is time to change one's mind. So the wish is asked right before EVERY step, the payment
// itself included, and it ends for good with the first thing the person does or the page has to ask: only a new press on "Pay" pays.
//
// The rule is turned round on purpose. Nobody has to remember to end the wish: EVERY press on a link or a button, every typed
// letter, "Back", Escape, every other visit and every open window ends it, also those of a part that is written later. The one press
// that does not is the second one of a double press on the button that made the wish (WALK-W12A-4, 2).
//
// A press never answers the question that it opened itself: not with its second half, and not with a key that is still held
// (WALK-W12A-5, 1).
//
// This page knows what its press did, and no more: another window, another person of the family or a slow server may have paid
// meanwhile. So no word here is about the state of the booking, unless the server has just been asked.
//
// Two pages have such a button. On the page of the steps it opens the page with the sum, and no money moves. On the page with the sum it
// sends that sum, and the server refuses every other one. Its answer is the page of the bank, so this page goes.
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
import { flushSync } from 'react-dom';
import { onBackButton } from '@/lib/back-button';
import { useLeaveGuard, useUnsaved } from './leave-guard';
import { useSend } from './use-send';
import type { Lost } from './use-send';

/** The sum the person sees and how they pay it: what the server gets, and nothing else. */
export type PayChoice = {
    use_wallet: boolean;
    /** Whole taka by card or bKash, as it stands on the button. */
    total: number;
    /** The discount code that is in this sum, and whether tokens are. */
    coupon?: string | null;
    use_tokens?: boolean;
    /** Only after the question about somebody else who is paying. */
    instead: boolean;
} & Partial<PassYes>;

/** The yes to a dearer doctor (plan-WP-19 decision 17). It goes with the payment of the difference, so nobody pays without having said it. */
export type PassYes = {
    offer_id: string;
    settle: 'pay_now';
    consent: true;
    version: number;
    shown_locale: string;
};

/** `go`: to the page with the sum. */
type How = 'go' | PayChoice;

/** Not exported as a value: nobody else can make one. */
class PayWish {
    constructor(readonly how: How) {}
}

type Fails = 'words' | 'recording';

/**
 * What became of the last press. `stopped`: the person did something else. `by_page`: they did not, a window opened by itself.
 * `changed`: the booking does not wait for a payment any more. `words`, `recording`: these could not be saved. `recording_lost`: no
 * answer came, so nobody knows whether it arrived. `not_paid`: the server was asked just now.
 */
export type Ended =
    | 'stopped'
    | 'by_page'
    | 'changed'
    | 'not_paid'
    | 'recording_lost'
    | Fails;

/** `left`: the page was left while a payment was out, and here it is again. */
export type Doubt = Lost | 'left';

/** What a step says when it has its answer. */
export type StepAnswer = {
    /** `isElsewhere`: the answer was another page, so this booking does not wait for a payment any more. */
    next: (isElsewhere: boolean) => void;
    /** `isUnknown`: no answer came, so it may have arrived all the same. */
    failed: (isUnknown?: boolean) => void;
    /** Another press took its place. */
    dropped: () => void;
};

/** Something that has to be safe before the payment. */
export type PayStep = {
    fails: Fails;
    run: (answer: StepAnswer) => void;
};

export type PayDesk = {
    /**
     * `saving`: a wish lives. `paying`: the payment is on its way, and nobody can take it back. `opening`: the page with the sum, or the
     * one of the bank, comes in place of this one.
     */
    phase: 'idle' | 'saving' | 'paying' | 'opening';
    ended: Ended | null;
    /** The person was told that these words cannot be saved: the next press pays without them. Typing takes that back. */
    knowsWords: boolean;
    /** A payment went out and nobody knows whether it arrived. No sentence may claim that nothing was paid. */
    doubt: Doubt | null;
    /** The page of the bank is long in coming: "Look" is offered beside the words that it opens. */
    isLate: boolean;
    /** The page with the sum did not come. Nothing was sent, so there is no doubt. */
    notOpened: Lost | null;
    /** What the server said to the last payment, until the next press. */
    errors: Record<string, string>;
    /** A new press begins: what was said about the last one goes. */
    clear: () => void;
    /** The person looked, and this booking still waits for its payment. */
    settle: () => void;
    /** The same, for a look that nobody pressed for: without a payment that went out there is nothing to say. */
    settleIfOut: () => void;
    press: (how: How, steps: PayStep[]) => void;
    stop: () => void;
};

const PRESSABLE =
    'a, button, summary, [role="button"], [role="link"], [role="menuitem"], [role="checkbox"], [role="radio"], [role="switch"]';

/** A button of the kit that waits for an answer. A press on it is none: it ends no wish, and it does not become one when the button is ready. */
const isBusy = (target: EventTarget | null) =>
    target instanceof Element &&
    target.closest(PRESSABLE)?.getAttribute('aria-disabled') === 'true';

const OPEN_WINDOW =
    '[role="dialog"][data-state="open"], [role="alertdialog"][data-state="open"]';

/** Also one that is going away: it can be pressed for as long as it is seen. */
const ANY_WINDOW = '[role="dialog"], [role="alertdialog"]';

/** A second press on the same spot within this time is the same press: nobody reads and decides that fast. */
const DOUBLE_PRESS_MS = 500;
const SAME_SPOT_PX = 24;

/**
 * The next page does not come, and this one is still here. The page with the sum: whoever waits gets the button back, it leads to the same
 * page. The page of the bank: the button stays shut, for a payment has begun; from now on the page offers to look what became of it.
 */
const GIVE_UP_OPENING_MS = 15_000;

type Press = {
    button: Element | null;
    /** The window it was made in. */
    box: Element | null;
    at: number;
    x: number;
    y: number;
};

/**
 * Enter or Space, from the moment it goes down until it is let go. This is how a press of a key is known, and not by its click: what a
 * browser writes into that click (a place, a count, a kind of pointer) is not the same in all of them, and no click says whether the
 * key is still down. Enter presses when it goes down and again and again while it is held, Space once, when it is let go.
 */
type Stroke = { key: string; at: number; hasPressed: boolean };

const PRESSING_KEYS = ['Enter', ' '];

/** They do nothing alone. Every other key is a decision: what comes after it is a new press. */
const SILENT_KEYS = ['Shift', 'Control', 'Alt', 'Meta'];

/** The hand fell twice on one spot. */
const isAgain = (
    press: Press,
    { detail, timeStamp, clientX, clientY }: MouseEvent,
) =>
    detail > 0 &&
    (clientX !== 0 || clientY !== 0) &&
    timeStamp - press.at < DOUBLE_PRESS_MS &&
    Math.hypot(clientX - press.x, clientY - press.y) < SAME_SPOT_PX;

/**
 * Payments that went out from this window and whose answer nobody has seen, by their address. They live as long as the window: the
 * phone keeps nothing, and the server cannot tell that one is on its way to it.
 */
const unseen = new Set<string>();

export function forgetPayments(): void {
    unseen.clear();
}

export function usePayDesk(
    { url }: { url: string | null },
    isOver: boolean,
): PayDesk {
    const [phase, setPhase] = useState<PayDesk['phase']>('idle');
    const [ended, setEnded] = useState<Ended | null>(null);
    const [knowsWords, setKnowsWords] = useState(false);
    const [doubt, setDoubt] = useState<Doubt | null>(() =>
        url !== null && unseen.has(url) ? 'left' : null,
    );
    const [isLate, setIsLate] = useState(false);
    const [notOpened, setNotOpened] = useState<Lost | null>(null);
    const { leaveNow, unsaved } = useLeaveGuard();
    const { errors, clear, send } = useSend();
    /** The one wish that lives. */
    const living = useRef<PayWish | null>(null);
    const isPaying = useRef(false);
    /** True while a step starts: its own visit is no other visit. */
    const isStarting = useRef(false);
    const lastPress = useRef<Press | null>(null);
    const stroke = useRef<Stroke | null>(null);
    /** The one that made the last wish. */
    const paying = useRef<Press | null>(null);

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

    const endByPage = useEffectEvent(() => end('by_page'));

    // The time ran out, or a recording began after the press: the phone asked for the microphone, and the answer came late.
    useEffect(() => {
        if (isOver || unsaved.recording) {
            // Both come from outside: a clock and a microphone. Once for each, and only while a wish lives.
            // oxlint-disable-next-line react/set-state-in-effect
            endByPage();
        }
    }, [isOver, unsaved.recording]);

    useEffect(() => {
        const stop = () => end('stopped');
        /** The finger or the mouse went down on a busy button. */
        let isDownOnBusy = false;
        /** It has done nothing yet. */
        const swallow = (event: Event) => {
            event.preventDefault();
            event.stopPropagation();
        };
        const onPress = (event: MouseEvent) => {
            const { target, timeStamp, clientX, clientY } = event;
            // A checkbox of ours sends a plain event after the press, for its form. That is no press.
            const key = event instanceof MouseEvent ? stroke.current : null;
            const last = lastPress.current;

            if (key?.hasPressed) {
                // Still held, however long: one stroke presses once.
                if (last !== null) {
                    last.at = timeStamp;
                }

                swallow(event);

                return;
            }

            if (isBusy(target) || (event.detail > 0 && isDownOnBusy)) {
                isDownOnBusy = false;

                if (key !== null) {
                    key.hasPressed = true;
                }

                swallow(event);

                return;
            }

            const element = target instanceof Element ? target : null;
            const pressed = element?.closest(PRESSABLE) ?? null;
            const box = element?.closest(ANY_WINDOW) ?? null;
            const isDouble =
                last !== null &&
                (key === null
                    ? isAgain(last, event)
                    : key.at - last.at < DOUBLE_PRESS_MS);
            // The place of a key is none: a press of the mouse after it is never on the same spot.
            const now: Press = {
                button: pressed,
                box,
                at: timeStamp,
                x: key === null ? clientX : NaN,
                y: key === null ? clientY : NaN,
            };

            if (key !== null) {
                key.hasPressed = true;
            }

            if (
                box !== null &&
                pressed !== null &&
                pressed !== last?.button &&
                // The window has its answer and only fades away, or the hand fell twice between two of its buttons.
                (box.getAttribute('data-state') === 'closed' ||
                    (isDouble &&
                        key === null &&
                        box === last.box &&
                        last.button !== null))
            ) {
                // Two buttons of one window, faster than anybody decides. Which one was meant? Nobody knows, so nothing is paid and
                // the second does nothing either (WALK-W12A-5, 2). A payment that is out stays out.
                lastPress.current = now;
                swallow(event);
                stop();

                return;
            }

            const press = isDouble ? last : now;

            press.at = timeStamp;
            lastPress.current = press;

            const isOut = living.current !== null || isPaying.current;
            const isSameButton =
                pressed !== null && pressed === paying.current?.button;

            if (
                (isOut &&
                    (isSameButton || (isDouble && press === paying.current))) ||
                // The question that the first one opened is not answered by the second.
                (isDouble && box !== press.box && pressed?.closest(OPEN_WINDOW))
            ) {
                // What it fell on may be another button, one of the window that is going away or one behind it.
                swallow(event);

                return;
            }

            if (pressed !== null && !pressed.matches(':disabled')) {
                stop();
            }
        };
        const onKey = ({ key, repeat, target, timeStamp }: KeyboardEvent) => {
            if (PRESSING_KEYS.includes(key)) {
                if (!repeat) {
                    stroke.current = {
                        key,
                        at: timeStamp,
                        hasPressed: isBusy(target),
                    };
                } else if (stroke.current?.key !== key) {
                    // Held since before this page or this window had the keyboard.
                    stroke.current = { key, at: timeStamp, hasPressed: true };
                }

                return;
            }

            if (lastPress.current !== null && !SILENT_KEYS.includes(key)) {
                lastPress.current.at = -Infinity;
            }

            if (key === 'Escape') {
                stop();
            }
        };
        const onKeyUp = ({ key }: KeyboardEvent) => {
            const ended = stroke.current;

            if (ended?.key === key) {
                // The click of Space comes right after this, still in the same task.
                window.setTimeout(() => {
                    if (stroke.current === ended) {
                        stroke.current = null;
                    }
                });
            }
        };
        /** A pointer presses now, or the window lost the keyboard and nobody will tell that the key was let go. */
        const forgetKey = () => {
            stroke.current = null;
        };
        const onDown = ({ target }: PointerEvent) => {
            forgetKey();
            isDownOnBusy = isBusy(target);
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
                end('by_page');
            }
        };
        const stopBack = onBackButton(stop);
        const stopVisits = router.on('before', ({ detail: { visit } }) => {
            if (!isStarting.current && !visit.async && !visit.prefetch) {
                end('by_page');
            }
        });

        // The browser asks its own question then, and the person may stay.
        window.addEventListener('beforeunload', stop);
        document.addEventListener('click', onPress, { capture: true });
        document.addEventListener('keydown', onKey, { capture: true });
        document.addEventListener('keyup', onKeyUp, { capture: true });
        document.addEventListener('pointerdown', onDown, { capture: true });
        window.addEventListener('blur', forgetKey);
        document.addEventListener('input', onTyped, { capture: true });
        document.addEventListener('focusin', onFocus, { capture: true });

        return () => {
            stop();
            stopBack();
            stopVisits();
            window.removeEventListener('beforeunload', stop);
            document.removeEventListener('click', onPress, { capture: true });
            document.removeEventListener('keydown', onKey, { capture: true });
            document.removeEventListener('keyup', onKeyUp, { capture: true });
            document.removeEventListener('pointerdown', onDown, {
                capture: true,
            });
            window.removeEventListener('blur', forgetKey);
            document.removeEventListener('input', onTyped, { capture: true });
            document.removeEventListener('focusin', onFocus, { capture: true });
        };
    }, [end]);

    // The page of the bank has come and gone: "Back" shows this one as it was left, with a button that waits for ever.
    useEffect(() => {
        if (phase !== 'opening') {
            return;
        }

        const isAtBank = url !== null && unseen.has(url);
        const isBack = () => {
            isPaying.current = false;
            setPhase('idle');

            if (isAtBank) {
                setDoubt('left');
            }
        };
        const timer = window.setTimeout(
            isAtBank ? () => setIsLate(true) : isBack,
            GIVE_UP_OPENING_MS,
        );
        const onShown = ({ persisted }: PageTransitionEvent) => {
            if (persisted) {
                isBack();
            }
        };

        window.addEventListener('pageshow', onShown);

        return () => {
            window.clearTimeout(timer);
            setIsLate(false);
            window.removeEventListener('pageshow', onShown);
        };
    }, [phase, url]);

    /** Asked right before every step. A window may have opened by itself (the session ends soon). */
    const isAlive = (wish: PayWish) => {
        if (living.current === wish && document.querySelector(OPEN_WINDOW)) {
            end('by_page');
        }

        return living.current === wish;
    };

    const sendPayment = (wish: PayWish) => {
        if (!isAlive(wish) || url === null) {
            return;
        }

        // Used up: one press, one payment.
        living.current = null;

        const answered = () => {
            isPaying.current = false;
            setPhase('idle');
        };

        if (wish.how === 'go') {
            isPaying.current = true;
            setPhase('opening');
            // Words that could not be saved were asked about already.
            leaveNow(() =>
                send(
                    'get',
                    url,
                    {},
                    {
                        leaves: true,
                        onDone: answered,
                        onRefused: (lost) => {
                            if (lost === 'line' || lost === 'server') {
                                setNotOpened(lost);
                            }

                            answered();
                        },
                        onInterrupted: answered,
                    },
                ),
            );

            return;
        }

        const wasUnseen = unseen.has(url);

        isPaying.current = true;
        setPhase('paying');
        unseen.add(url);
        send('post', url, wish.how, {
            leaves: true,
            onAway: () => {
                // It stays unseen: only the server can say what becomes of it at the bank.
                // At once: the browser asks "leave the page?" for as long as a payment is on its way.
                flushSync(() => {
                    setDoubt(null);
                    setPhase('opening');
                });
            },
            onDone: () => {
                unseen.delete(url);
                setDoubt(null);
                answered();
            },
            onRefused: (lost) => {
                if (
                    lost === 'refused' ||
                    (lost === 'turned_away' && !wasUnseen)
                ) {
                    unseen.delete(url);
                }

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
        });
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
                        // Let go, over, or paid by somebody of the family. No payment went out here, so there is no doubt about one.
                        end('changed');
                    } else {
                        go(wish, later);
                    }
                }),
            failed: (isUnknown = false) =>
                once(() =>
                    end(
                        isUnknown && step.fails === 'recording'
                            ? 'recording_lost'
                            : step.fails,
                    ),
                ),
            dropped: () => once(() => end('by_page')),
        });
        isStarting.current = wasStarting;
    };

    const settle = () => {
        if (url !== null) {
            unseen.delete(url);
        }

        isPaying.current = false;
        setPhase('idle');
        setDoubt(null);
        setEnded('not_paid');
    };

    return {
        phase,
        ended,
        knowsWords,
        doubt,
        isLate,
        notOpened,
        errors,
        clear: () => {
            clear();
            setNotOpened(null);
            setEnded((now) => (now === 'changed' ? now : null));
        },
        settle,
        settleIfOut: () => {
            if (url !== null && unseen.has(url)) {
                settle();
            }
        },
        press: (how, steps) => {
            if (isPaying.current || isOver || ended === 'changed') {
                return;
            }

            const wish = new PayWish(how);

            living.current = wish;
            paying.current = lastPress.current;
            setEnded(null);
            setPhase('saving');
            go(wish, steps);
        },
        stop: () => end('stopped'),
    };
}
