// TimeInput 44:360 Kind=Time: typed "7:30 pm" or "19:30" (Bangla digits too), shown as
// "7:30 pm" (the kit's time style, BR-12), sent as "HH:MM" in 24 hours. A Dhaka wall-clock time:
// no time zone is applied here; the screen that combines it with a date decides.
import { Clock } from 'lucide-react';
import type { ComponentProps } from 'react';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { fieldBox } from './field-styles';
import { useSwitchedOff } from './switched-off';
import { parseTime } from './parse';
import { useParsedField } from './parsed-field';
import type { FieldResult } from './parsed-field';

export type TimeInputProps = Omit<
    ComponentProps<'input'>,
    'type' | 'value' | 'defaultValue' | 'onChange' | 'name'
> & {
    /** "HH:MM", 24 hours; null clears the box. */
    value?: string | null;
    defaultValue?: string | null;
    onValueChange?: (result: FieldResult<string>) => void;
    name?: string;
};

export function TimeInput({
    value,
    defaultValue,
    onValueChange,
    name,
    required,
    disabled,
    className,
    onBlur,
    ...props
}: TimeInputProps) {
    const { t } = useI18n();
    const field = useParsedField<string, 'empty' | 'invalid'>({
        value,
        defaultValue,
        toText: (hhmm) => {
            const parsed = parseTime(hhmm);

            return parsed.ok ? parsed.display : hhmm;
        },
        parse: (text) => {
            const parsed = parseTime(text);

            return parsed.ok ? { ok: true, value: parsed.value } : parsed;
        },
        message: (reason) =>
            reason === 'empty'
                ? required
                    ? t('forms.required')
                    : undefined
                : t('forms.time.invalid'),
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
                inputMode="text"
                autoComplete="off"
                placeholder={t('forms.time.placeholder')}
                required={required}
                value={field.text}
                onChange={(event) => field.change(event.target.value)}
                className={cn(fieldBox, 'min-h-touch pr-11', className)}
                {...props}
                {...off}
            />
            <Icon
                icon={Clock}
                size="md"
                tone="default"
                className={cn(
                    'pointer-events-none absolute top-1/2 right-3 -translate-y-1/2',
                    disabled && 'text-text-disabled',
                )}
            />
            {name ? (
                <input type="hidden" name={name} value={field.submitValue} />
            ) : null}
        </span>
    );
}
