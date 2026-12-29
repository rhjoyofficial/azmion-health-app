// OtpInput 44:457 (Empty, Typing, Filled, Error) and PinInput 44:486 (Empty, Partial, Full, Error).
// Both sit on the starter's `input-otp` package: ONE real input (so paste, the phone's code
// suggestion and screen readers work) drawn as boxes or dots. Typed Bangla digits become Latin
// (R17). The PIN is masked: the real input is a password field and the dots never show a digit.
import { OTPInput } from 'input-otp';
import type { ComponentProps } from 'react';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { useSwitchedOff } from './switched-off';

const DIGITS_ONLY = '^[0-9০-৯]+$';

type CodeProps = Omit<
    ComponentProps<'input'>,
    'value' | 'defaultValue' | 'onChange' | 'maxLength' | 'type' | 'children'
> & {
    value?: string;
    onChange?: (value: string) => void;
    /** Called once all boxes are filled, with the Latin digits. */
    onComplete?: (value: string) => void;
};

const toLatin = (text: string) => applyDigits(text, 'latin');

export function OtpInput({
    length = 6,
    value,
    onChange,
    onComplete,
    disabled,
    className,
    ...props
}: CodeProps & { length?: number }) {
    const { digits } = useI18n();
    const invalid = props['aria-invalid'] === true;
    const off = useSwitchedOff<HTMLInputElement>({ ...props, disabled });

    return (
        <OTPInput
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
            pasteTransformer={(pasted) => toLatin(pasted).replace(/\D/g, '')}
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
    );
}

export function PinInput({
    length = 4,
    value,
    onChange,
    onComplete,
    disabled,
    className,
    ...props
}: CodeProps & { length?: 4 | 5 | 6 }) {
    const invalid = props['aria-invalid'] === true;
    const off = useSwitchedOff<HTMLInputElement>({ ...props, disabled });

    return (
        <OTPInput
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
            pasteTransformer={(pasted) => toLatin(pasted).replace(/\D/g, '')}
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
    );
}
