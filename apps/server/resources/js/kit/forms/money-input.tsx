// MoneyInput 44:360: whole taka only (BR-11). Digits and grouping commas are read, Bangla digits
// too (R17); "12.5" or "1e3" is refused with a hint, never rounded or cut. The value is an integer
// (at most Number.MAX_SAFE_INTEGER); "৳" stands after the number as on every money text.
import { useId } from 'react';
import type { ComponentProps } from 'react';
import { formatNumber, formatMoney } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { fieldBox } from './field-styles';
import { useSwitchedOff } from './switched-off';
import { parseMoney } from './parse';
import type { MoneyReason } from './parse';
import { useParsedField } from './parsed-field';
import type { FieldResult } from './parsed-field';

export type MoneyInputProps = Omit<
    ComponentProps<'input'>,
    'type' | 'value' | 'defaultValue' | 'onChange' | 'name' | 'min' | 'max'
> & {
    /** Whole taka; null clears the box. */
    value?: number | null;
    defaultValue?: number | null;
    onValueChange?: (result: FieldResult<number>) => void;
    min?: number;
    max?: number;
    name?: string;
};

export function MoneyInput({
    value,
    defaultValue,
    onValueChange,
    min,
    max,
    name,
    required,
    disabled,
    className,
    onBlur,
    'aria-describedby': describedBy,
    ...props
}: MoneyInputProps) {
    const { t, digits, grouping } = useI18n();
    const suffixId = `${useId()}-suffix`;
    const money = (taka: number) => formatMoney(taka, { digits, grouping });
    const field = useParsedField<number, MoneyReason>({
        value,
        defaultValue,
        toText: (taka) => formatNumber(taka, { digits: 'latin', grouping }),
        parse: (text) => parseMoney(text, { min, max }),
        message: (reason) => {
            switch (reason) {
                case 'empty':
                    return required ? t('forms.required') : undefined;
                case 'not_whole':
                    return t('forms.money.not_whole');
                case 'too_large':
                    return max === undefined
                        ? t('forms.money.too_large')
                        : t('forms.money.at_most', { amount: money(max) });
                case 'too_small':
                    return t('forms.money.at_least', {
                        amount: money(min ?? 0),
                    });
                default:
                    return t('forms.money.invalid');
            }
        },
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
            <input
                type="text"
                inputMode="numeric"
                autoComplete="off"
                required={required}
                value={field.text}
                aria-describedby={[describedBy, suffixId]
                    .filter(Boolean)
                    .join(' ')}
                onChange={(event) => field.change(event.target.value)}
                className={cn(fieldBox, 'min-h-touch pr-9', className)}
                {...props}
                {...off}
            />
            {/* Inactive with the field while disabled (WCAG 1.4.3), see PhoneInput. */}
            <span
                aria-hidden
                aria-disabled={disabled || undefined}
                className={cn(
                    'pointer-events-none absolute inset-y-0 right-3 flex items-center text-body-strong text-text-secondary',
                    disabled && 'text-text-disabled',
                )}
            >
                ৳
            </span>
            <span id={suffixId} className="sr-only">
                {t('forms.money.suffix')}
            </span>
            {name ? (
                <input type="hidden" name={name} value={field.submitValue} />
            ) : null}
        </span>
    );
}
