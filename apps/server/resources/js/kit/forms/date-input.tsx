// DateInput 44:360 Kind=Date: typed DD/MM/YYYY (also with - or ., Bangla digits too) or picked
// from the calendar popover; sent as "YYYY-MM-DD" (BR-12). "31/02/2027" is not a date and says so.
import * as Popover from '@radix-ui/react-popover';
import { CalendarDays } from 'lucide-react';
import { useState } from 'react';
import type { ComponentProps } from 'react';
import { Icon } from '@/kit/icons/icon';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { Calendar } from './calendar';
import { fieldBox } from './field-styles';
import { useSwitchedOff } from './switched-off';
import { isoToDisplay, parseDate } from './parse';
import type { DateReason } from './parse';
import { useParsedField } from './parsed-field';
import type { FieldResult } from './parsed-field';

export type DateInputProps = Omit<
    ComponentProps<'input'>,
    'type' | 'value' | 'defaultValue' | 'onChange' | 'name' | 'min' | 'max'
> & {
    /** "YYYY-MM-DD"; null clears the box. */
    value?: string | null;
    defaultValue?: string | null;
    onValueChange?: (result: FieldResult<string>) => void;
    /** Earliest and latest day allowed, "YYYY-MM-DD", inclusive. */
    min?: string;
    max?: string;
    /** Today in the calendar (defaults to today in Dhaka). */
    today?: string;
    name?: string;
};

export function DateInput({
    value,
    defaultValue,
    onValueChange,
    min,
    max,
    today,
    name,
    required,
    disabled,
    className,
    onBlur,
    ...props
}: DateInputProps) {
    const { t, digits } = useI18n();
    const [open, setOpen] = useState(false);
    const shown = (iso: string) => applyDigits(isoToDisplay(iso), digits);
    const field = useParsedField<string, DateReason>({
        value,
        defaultValue,
        toText: isoToDisplay,
        parse: (text) => {
            const parsed = parseDate(text, { min, max });

            return parsed.ok ? { ok: true, value: parsed.iso } : parsed;
        },
        message: (reason) => {
            switch (reason) {
                case 'empty':
                    return required ? t('forms.required') : undefined;
                case 'not_real':
                    return t('forms.date.not_real');
                case 'before_min':
                    return t('forms.date.before_min', {
                        date: shown(min ?? ''),
                    });
                case 'after_max':
                    return t('forms.date.after_max', {
                        date: shown(max ?? ''),
                    });
                default:
                    return t('forms.date.format');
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
        <Popover.Root open={open} onOpenChange={setOpen}>
            <Popover.Anchor asChild>
                <span className="relative block">
                    <input
                        type="text"
                        inputMode="numeric"
                        autoComplete="off"
                        placeholder={t('forms.date.placeholder')}
                        required={required}
                        value={field.text}
                        onChange={(event) => field.change(event.target.value)}
                        className={cn(fieldBox, 'min-h-touch pr-12', className)}
                        {...props}
                        {...off}
                    />
                    <Popover.Trigger asChild>
                        <button
                            type="button"
                            disabled={disabled}
                            aria-label={t('forms.date.open_calendar')}
                            className="absolute top-1/2 right-0 inline-flex size-touch -translate-y-1/2 items-center justify-center rounded-md border-2 border-transparent bg-clip-padding text-icon-default hover:bg-surface-sunken disabled:cursor-not-allowed disabled:text-text-disabled disabled:hover:bg-transparent"
                        >
                            <Icon icon={CalendarDays} />
                        </button>
                    </Popover.Trigger>
                    {name ? (
                        <input
                            type="hidden"
                            name={name}
                            value={field.submitValue}
                        />
                    ) : null}
                </span>
            </Popover.Anchor>
            <Popover.Portal>
                <Popover.Content
                    align="end"
                    sideOffset={4}
                    aria-label={t('forms.date.open_calendar')}
                    className="z-50 rounded-lg border border-border-default bg-surface-raised shadow-modal"
                    onOpenAutoFocus={(event) => event.preventDefault()}
                >
                    <Calendar
                        value={field.result.value}
                        min={min}
                        max={max}
                        today={today}
                        focusOnMount
                        onSelect={(iso) => {
                            field.change(isoToDisplay(iso));
                            setOpen(false);
                        }}
                    />
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}
