// Textarea 44:396: five states and a counter when maxLength is set. The counter is part of the
// field's description, so a screen reader hears "120 of 500 characters".
import { useId, useState } from 'react';
import type { ChangeEvent, ComponentProps } from 'react';
import { formatNumber } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { fieldBox } from './field-styles';
import { useSwitchedOff } from './switched-off';

export function Textarea({
    className,
    maxLength,
    value,
    defaultValue,
    onChange,
    rows = 4,
    'aria-describedby': describedBy,
    ...props
}: ComponentProps<'textarea'>) {
    const { t, digits, grouping } = useI18n();
    const off = useSwitchedOff(props);
    const counterId = `${useId()}-counter`;
    const [ownLength, setOwnLength] = useState(
        String(defaultValue ?? '').length,
    );
    const length = value === undefined ? ownLength : String(value).length;

    const handleChange = (event: ChangeEvent<HTMLTextAreaElement>) => {
        setOwnLength(event.target.value.length);
        onChange?.(event);
    };

    return (
        <span className="flex flex-col gap-1">
            <textarea
                rows={rows}
                maxLength={maxLength}
                value={value}
                defaultValue={defaultValue}
                onChange={handleChange}
                aria-describedby={
                    [describedBy, maxLength ? counterId : undefined]
                        .filter(Boolean)
                        .join(' ') || undefined
                }
                className={cn(fieldBox, 'min-h-24 py-2.5', className)}
                {...props}
                {...off}
            />
            {maxLength ? (
                <span
                    id={counterId}
                    className={cn(
                        'self-end text-caption-regular',
                        length >= maxLength
                            ? 'text-text-danger'
                            : 'text-text-secondary',
                    )}
                >
                    <span aria-hidden>
                        {formatNumber(length, { digits, grouping })} /{' '}
                        {formatNumber(maxLength, { digits, grouping })}
                    </span>
                    <span className="sr-only">
                        {t('common.field.counter', {
                            count: length,
                            max: maxLength,
                        })}
                    </span>
                </span>
            ) : null}
        </span>
    );
}
