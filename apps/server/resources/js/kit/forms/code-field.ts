// What OtpInput and PinInput do beyond the package `input-otp`, which selects only the LAST digit of a full field: whoever typed the
// right code over a wrong one sent five old digits and one new one, and in a PIN nobody can see that.
// 1. Typing or pasting into a full field begins anew. The backspace key still takes one digit back.
// 2. A refused code empties itself, takes the cursor, and its message is read out, each time.
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import type { RefObject } from 'react';
import { applyDigits } from '@/kit/i18n/format';

type Input = RefObject<HTMLInputElement | null>;

const digitsOf = (text: string | null | undefined) =>
    applyDigits(text ?? '', 'latin').replace(/\D/g, '');

/** Puts `text` in the place of everything in the field, so that React and the package hear of it as of any typing. */
function replaceAll(input: HTMLInputElement, text: string): void {
    input.setRangeText(text, 0, input.value.length, 'end');
    input.dispatchEvent(new InputEvent('input', { bubbles: true, data: text }));
}

export function useBeginAnew(ref: Input, length: number): void {
    useEffect(() => {
        const input = ref.current;

        if (input === null) {
            return;
        }

        const isFull = () =>
            input.value.length >= length && !input.readOnly && !input.disabled;
        const typed = (event: InputEvent) => {
            const digits = digitsOf(event.data);

            if (
                !isFull() ||
                digits === '' ||
                !event.inputType.startsWith('insert') ||
                event.inputType === 'insertFromPaste'
            ) {
                return;
            }

            if (event.cancelable) {
                event.preventDefault();
                replaceAll(input, digits.slice(0, length));
            } else {
                // A keyboard that is still composing cannot be stopped: what it writes takes the place of everything.
                input.setSelectionRange(0, input.value.length);
            }
        };
        // Before the package takes the paste (React listens further out): it puts it where the selection is.
        const pasted = (event: ClipboardEvent) => {
            if (isFull() && digitsOf(event.clipboardData?.getData('text'))) {
                input.setSelectionRange(0, input.value.length);
            }
        };
        input.addEventListener('beforeinput', typed);
        input.addEventListener('paste', pasted);

        return () => {
            input.removeEventListener('beforeinput', typed);
            input.removeEventListener('paste', pasted);
        };
    }, [ref, length]);
}

type Answer = { hasProblem: boolean };

type VisitDetail = {
    visit?: { id?: string; method: string };
    visitId?: string;
    page?: { props: Record<string, unknown> };
};

/**
 * The page came back with a problem of the whole page (a code that is too old, too many tries). A request for the second step is none,
 * nor the answer to it: that one belongs to the step-up dialog, which marks it `inDialog`.
 */
function hasProblem(page: VisitDetail['page']): boolean {
    type Holder = {
        problem?: { code?: string; inDialog?: boolean } | null;
    };
    // The change of a phone number keeps its own beside the page's.
    const holders = [page?.props, page?.props.phoneChange] as (
        | Holder
        | null
        | undefined
    )[];

    return holders.some((holder) => {
        const problem = holder?.problem;

        return (
            Boolean(problem) &&
            problem?.code !== 'step_up_required' &&
            problem?.inDialog !== true
        );
    });
}

/**
 * A new object each time a try is over: the page checked its own form and sent nothing, or the server answered a write with a page. The
 * words on the page cannot tell it, they are often the same as after the last try. Inertia says it all to the document.
 */
function useAnswers(ref: Input): Answer | null {
    const [answer, setAnswer] = useState<Answer | null>(null);

    useEffect(() => {
        let writing: string | undefined;
        let got: Answer | null = null;
        let timer = 0;
        const detailOf = (event: Event) =>
            (event as CustomEvent<VisitDetail>).detail;
        const listeners: Record<string, (event: Event) => void> = {
            submit: (event) => {
                if (ref.current === null || event.target !== ref.current.form) {
                    return;
                }

                // After the handler of the form: if it has sent something, the server says how it went.
                window.clearTimeout(timer);
                timer = window.setTimeout(() => {
                    if (writing === undefined) {
                        setAnswer({ hasProblem: false });
                    }
                });
            },
            'inertia:start': (event) => {
                const { visit } = detailOf(event);

                if (visit && visit.method !== 'get') {
                    writing = visit.id;
                    got = null;
                }
            },
            'inertia:success': (event) => {
                const { visitId, page } = detailOf(event);

                if (visitId === writing) {
                    got = { hasProblem: hasProblem(page) };
                }
            },
            'inertia:finish': (event) => {
                if (detailOf(event).visit?.id !== writing) {
                    return;
                }

                writing = undefined;

                if (got !== null) {
                    setAnswer(got);
                }
            },
        };
        listeners['inertia:error'] = listeners['inertia:success']!;
        const all = Object.entries(listeners);
        all.forEach(([name, listen]) =>
            document.addEventListener(name, listen),
        );

        return () => {
            window.clearTimeout(timer);
            all.forEach(([name, listen]) =>
                document.removeEventListener(name, listen),
            );
        };
    }, [ref]);

    return answer;
}

/** Whether the cursor belongs here: no field before this one is wrong, and nothing else is asked for first. */
function isFirst(input: HTMLInputElement, isInvalid: boolean): boolean {
    const around: ParentNode =
        input.form ??
        input.closest('[role="dialog"], [role="alertdialog"]') ??
        document;
    const first = around.querySelector(
        isInvalid ? '[aria-invalid="true"]' : '[data-input-otp]',
    );

    return first === null || first === input;
}

/** The message under the field, as the field names it (`aria-describedby`). */
const messageOf = (input: HTMLInputElement) =>
    (input.getAttribute('aria-describedby') ?? '')
        .split(' ')
        .filter((id) => id.endsWith('-error'))
        .map((id) => document.getElementById(id)?.textContent ?? '')
        .join(' ')
        .trim();

/**
 * Empties the field after a refusal and puts the cursor in it. When the cursor was there already the message is put into `region`, an
 * empty live region: a screen reader reads the description of a field only on the way into it. The next typing takes it out again.
 * `cursorTo`: the field that takes the cursor instead, the first one of a PIN that is typed twice.
 */
export function useRefused(
    ref: Input,
    {
        isInvalid,
        empty,
        region,
        cursorTo = ref,
    }: {
        isInvalid: boolean;
        empty: () => void;
        region: RefObject<HTMLElement | null>;
        cursorTo?: Input;
    },
): void {
    const answer = useAnswers(ref);
    const seen = useRef(answer);
    const refused = useEffectEvent(() => {
        const input = ref.current;

        if (input === null) {
            return;
        }

        empty();

        const target = cursorTo.current;

        if (target === null || !isFirst(input, isInvalid)) {
            return;
        }

        if (document.activeElement === target) {
            const live = region.current;

            if (live !== null) {
                live.replaceChildren(messageOf(target));
                target.addEventListener('input', () => live.replaceChildren(), {
                    once: true,
                });
            }
        } else {
            target.focus();
        }
    });

    useEffect(() => {
        if (answer === seen.current) {
            return;
        }

        seen.current = answer;

        if (answer !== null && (isInvalid || answer.hasProblem)) {
            refused();
        }
        // Only an answer is a reason to look: the words may stand there from the last try.
    }, [answer, isInvalid]);
}
