// Select 44:360 Kind=Select. A native <select>: the phone's own picker on mobile (large, easy
// for older patients), typeahead and long-list scrolling for free (plan-WP-06 departure 13).
import { ChevronDown } from 'lucide-react';
import type { ComponentProps } from 'react';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { fieldBox } from './field-styles';

export type SelectOption = { value: string; label: string; disabled?: boolean };

export function Select({
    options,
    placeholder,
    className,
    value,
    defaultValue,
    ...props
}: Omit<ComponentProps<'select'>, 'children'> & {
    options: SelectOption[];
    /** Shown while nothing is chosen; false hides it. */
    placeholder?: string | false;
}) {
    const { t } = useI18n();
    const showPlaceholder = placeholder !== false;
    // Uncontrolled with a placeholder: start on the placeholder, not on the first option.
    const initial =
        value === undefined
            ? (defaultValue ?? (showPlaceholder ? '' : undefined))
            : undefined;

    return (
        <span className="relative block">
            <select
                className={cn(
                    fieldBox,
                    'min-h-touch appearance-none pr-10',
                    className,
                )}
                value={value}
                defaultValue={initial}
                {...props}
            >
                {showPlaceholder ? (
                    <option value="" disabled>
                        {placeholder || t('common.field.select_placeholder')}
                    </option>
                ) : null}
                {options.map((option) => (
                    <option
                        key={option.value}
                        value={option.value}
                        disabled={option.disabled}
                    >
                        {option.label}
                    </option>
                ))}
            </select>
            <Icon
                icon={ChevronDown}
                size="sm"
                tone="default"
                className="pointer-events-none absolute top-1/2 right-3 -translate-y-1/2"
            />
        </span>
    );
}
