// OtpInput 44:457 (Empty, Typing, Filled, Error) and PinInput 44:486 (Empty, Partial, Full, Error).
// Both sit on the starter's `input-otp` package: ONE real input (so paste, the phone's code
// suggestion and screen readers work) drawn as boxes or dots. Typed Bangla digits become Latin
// (R17). The PIN is masked: the real input is a password field and the dots never show a digit.
import { OTPInput } from 'input-otp';
import { useRef } from 'react';
import type { ComponentProps, RefObject } from 'react';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { useBeginAnew, useRefused } from './code-field';
import { useSwitchedOff } from './switched-off';

const DIGITS_ONLY = '^[0-9০-৯]+$';

type CodeProps = Omit<
    ComponentProps<'input'>,
    | 'value'
    | 'defaultValue'
    | 'onChange'
    | 'maxLength'
    | 'type'
    | 'children'
    | 'ref'
> & {
    ref?: RefObject<HTMLInputElement | null>;
    value?: string;
    onChange?: (value: string) => void;
    /** Called once all boxes are filled, with the Latin digits. */
    onComplete?: (value: string) => void;
    /** Empties it after a refusal. Left out: this field alone, when it is full (a code that is not whole yet is only to be finished). */
    onRefused?: () => void;
    /** The field that takes the cursor after a refusal, when it is not this one. */
    cursorTo?: RefObject<HTMLInputElement | null>;
};

const toLatin = (text: string) => applyDigits(text, 'latin');

/** The behaviour of both fields after their looks (code-field.ts): the ref of the input, and what is read out after a refusal. */
function useCodeField({
    length,
    value = '',
    onChange,
    onRefused,
    cursorTo,
    ref: given,
    ...props
}: CodeProps & { length: number }) {
    const own = useRef<HTMLInputElement>(null);
    const ref = given ?? own;
    useBeginAnew(ref, length);
    const { key, words } = useRefused(ref, {
        isInvalid: props['aria-invalid'] === true,
        empty: () => {
            if (onRefused) {
                onRefused();
            } else if (value.length >= length) {
                onChange?.('');
            }
        },
        cursorTo,
    });

    return {
        ref,
        said: (
            <span aria-live="assertive" className="sr-only">
                {value === '' ? <span key={key}>{words}</span> : null}
            </span>
        ),
    };
}

export function OtpInput({
    length = 6,
    value,
    onChange,
    onComplete,
    onRefused,
    cursorTo,
    ref: given,
    disabled,
    className,
    ...props
}: CodeProps & { length?: number }) {
    const { digits } = useI18n();
    const invalid = props['aria-invalid'] === true;
    const off = useSwitchedOff<HTMLInputElement>({ ...props, disabled });
    const { ref, said } = useCodeField({
        ...props,
        length,
        value,
        onChange,
        onRefused,
        cursorTo,
        ref: given,
    });

    return (
        <>
            <OTPInput
                ref={ref}
                maxLength={length}
                value={value}
                onChange={(next: string) => {
                    // The package takes a code that is pasted also where it is only to read.
                    if (!disabled) {
                        onChange?.(toLatin(next));
                    }
                }}
                onComplete={(next: string) => onComplete?.(toLatin(next))}
                pattern={DIGITS_ONLY}
                pasteTransformer={(pasted) =>
                    toLatin(pasted).replace(/\D/g, '')
                }
                inputMode="numeric"
                autoComplete="one-time-code"
                pushPasswordManagerStrategy="none"
                containerClassName={cn(
                    'group flex items-center gap-2 has-disabled:cursor-not-allowed has-aria-disabled:cursor-not-allowed',
                    className,
                )}
                render={({ slots }) =>
                    slots.map((slot, index) => (
                        <div
                            key={index}
                            className={cn(
                                'relative flex h-12 w-10 items-center justify-center rounded-md border bg-surface-card text-h1 text-text-primary transition-colors motion-reduce:transition-none',
                                invalid
                                    ? 'border-border-danger'
                                    : slot.isActive
                                      ? 'border-2 border-border-focus'
                                      : 'border-border-control',
                                disabled &&
                                    'border-border-default bg-surface-sunken text-text-disabled',
                            )}
                        >
                            {slot.char === null
                                ? null
                                : applyDigits(slot.char, digits)}
                            {slot.hasFakeCaret ? (
                                <span
                                    aria-hidden
                                    className="absolute h-6 w-px animate-pulse bg-text-primary motion-reduce:animate-none"
                                />
                            ) : null}
                        </div>
                    ))
                }
                {...props}
                {...off}
            />
            {said}
        </>
    );
}

export function PinInput({
    length = 4,
    value,
    onChange,
    onComplete,
    onRefused,
    cursorTo,
    ref: given,
    disabled,
    className,
    ...props
}: CodeProps & { length?: 4 | 5 | 6 }) {
    const invalid = props['aria-invalid'] === true;
    const off = useSwitchedOff<HTMLInputElement>({ ...props, disabled });
    const { ref, said } = useCodeField({
        ...props,
        length,
        value,
        onChange,
        onRefused,
        cursorTo,
        ref: given,
    });

    return (
        <>
            <OTPInput
                ref={ref}
                type="password"
                maxLength={length}
                value={value}
                onChange={(next: string) => {
                    // The package takes a code that is pasted also where it is only to read.
                    if (!disabled) {
                        onChange?.(toLatin(next));
                    }
                }}
                onComplete={(next: string) => onComplete?.(toLatin(next))}
                pattern={DIGITS_ONLY}
                pasteTransformer={(pasted) =>
                    toLatin(pasted).replace(/\D/g, '')
                }
                inputMode="numeric"
                autoComplete="off"
                pushPasswordManagerStrategy="none"
                containerClassName={cn(
                    'flex min-h-touch items-center gap-4 px-2 has-disabled:cursor-not-allowed has-aria-disabled:cursor-not-allowed',
                    className,
                )}
                render={({ slots, isFocused }) =>
                    slots.map((slot, index) => (
                        <div
                            key={index}
                            aria-hidden
                            className={cn(
                                'size-4 rounded-full border-2 transition-colors motion-reduce:transition-none',
                                invalid
                                    ? 'border-surface-danger bg-surface-danger'
                                    : slot.char !== null
                                      ? 'border-surface-primary bg-surface-primary'
                                      : isFocused && slot.isActive
                                        ? 'border-border-focus'
                                        : 'border-border-control',
                                disabled &&
                                    'border-border-default bg-surface-sunken',
                            )}
                        />
                    ))
                }
                {...props}
                {...off}
            />
            {said}
        </>
    );
}
