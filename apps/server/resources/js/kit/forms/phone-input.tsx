// PhoneInput 44:360 Kind=Phone: a Bangladesh mobile number. "+880" is fixed in front (Figma),
// the person types the rest in any common shape ("01712345678", "1712-345678", Bangla digits);
// the value is E.164 "+8801712345678". With `name`, a hidden input sends that value in a plain
// form submit (or the raw text when it cannot be read, so the server's message explains it).
import { useId } from 'react';
import type { ComponentProps } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { fieldBox } from './field-styles';
import { useSwitchedOff } from './switched-off';
import { formatPhoneNational, parsePhone } from './parse';
import { useParsedField } from './parsed-field';
import type { FieldResult } from './parsed-field';

export type PhoneInputProps = Omit<
    ComponentProps<'input'>,
    'type' | 'value' | 'defaultValue' | 'onChange' | 'name'
> & {
    /** E.164, for example "+8801712345678"; null clears the box. */
    value?: string | null;
    defaultValue?: string | null;
    onValueChange?: (result: FieldResult<string>) => void;
    name?: string;
};

export function PhoneInput({
    value,
    defaultValue,
    onValueChange,
    name,
    required,
    disabled,
    className,
    onBlur,
    'aria-describedby': describedBy,
    ...props
}: PhoneInputProps) {
    const { t } = useI18n();
    const prefixId = `${useId()}-prefix`;
    const field = useParsedField<string, 'empty' | 'invalid'>({
        value,
        defaultValue,
        toText: (e164) => formatPhoneNational(e164.replace(/^\+880/, '')),
        parse: (text) => {
            const parsed = parsePhone(text);

            return parsed.ok ? { ok: true, value: parsed.e164 } : parsed;
        },
        message: (reason) =>
            reason === 'empty'
                ? required
                    ? t('forms.required')
                    : undefined
                : t('forms.phone.invalid'),
        onValueChange,
    });
    const off = useSwitchedOff<HTMLInputElement>({
        ...props,
        disabled,
        onBlur: (event) => {
            field.tidy();
            onBlur?.(event);
        },
    });

    return (
        <span className="relative block">
            {/* Part of the field: inactive with it, so it needs no contrast while disabled
                (WCAG 1.4.3; aria-disabled tells checkers so, aria-hidden keeps it silent). */}
            <span
                aria-hidden
                aria-disabled={disabled || undefined}
                className={cn(
                    'pointer-events-none absolute inset-y-0 left-3 flex items-center gap-2 text-body-strong text-text-primary',
                    disabled && 'text-text-disabled',
                )}
            >
                <span>+880</span>
                <span className="h-5 w-px bg-border-default" />
            </span>
            <input
                type="tel"
                inputMode="tel"
                autoComplete="tel-national"
                placeholder="1XXX-XXXXXX"
                required={required}
                value={field.text}
                aria-describedby={[prefixId, describedBy]
                    .filter(Boolean)
                    .join(' ')}
                onChange={(event) => field.change(event.target.value)}
                className={cn(fieldBox, 'min-h-touch pl-17', className)}
                {...props}
                {...off}
            />
            <span id={prefixId} className="sr-only">
                {t('forms.phone.prefix')}
            </span>
            {name ? (
                <input type="hidden" name={name} value={field.submitValue} />
            ) : null}
        </span>
    );
}
