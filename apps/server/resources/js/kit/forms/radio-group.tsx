// RadioGroup 45:238: Off, On x Default, Focus, Disabled; one choice from a short list. Radix
// underneath: arrow keys move and choose, Tab enters and leaves the group as one stop. The whole
// 44 px row (circle + label) is the click target, as in checkbox.tsx. With `name`, a plain form submit sends the value.
import * as RadioPrimitive from '@radix-ui/react-radio-group';
import { useId } from 'react';
import type { ReactNode } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { FieldError } from './form-field';

export type RadioOption<T extends string> = {
    value: T;
    label: ReactNode;
    hint?: ReactNode;
    disabled?: boolean;
};

export function RadioGroup<T extends string>({
    label,
    hint,
    error,
    options,
    value,
    defaultValue,
    onChange,
    name,
    required = false,
    disabled = false,
    orientation = 'vertical',
    className,
}: {
    label: ReactNode;
    hint?: ReactNode;
    error?: string;
    options: RadioOption<T>[];
    /** `null` = nothing chosen (a form that starts clean again); left out = the group keeps it itself. */
    value?: T | null;
    defaultValue?: T;
    onChange?: (value: T) => void;
    name?: string;
    required?: boolean;
    disabled?: boolean;
    orientation?: 'vertical' | 'horizontal';
    className?: string;
}) {
    const { t } = useI18n();
    const id = `radio-${useId()}`;
    const labelId = `${id}-label`;
    const hintId = hint ? `${id}-hint` : undefined;
    const errorId = error ? `${id}-error` : undefined;

    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            <span
                id={labelId}
                className={cn(
                    'text-label text-text-primary',
                    disabled && 'text-text-disabled',
                )}
            >
                {label}
                {required ? (
                    <span className="ml-1 text-text-danger">
                        <span aria-hidden>*</span>
                        <span className="sr-only">
                            ({t('common.field.required')})
                        </span>
                    </span>
                ) : null}
            </span>
            <RadioPrimitive.Root
                aria-labelledby={labelId}
                aria-describedby={
                    [hintId, errorId].filter(Boolean).join(' ') || undefined
                }
                aria-invalid={error ? true : undefined}
                value={value}
                defaultValue={defaultValue}
                onValueChange={(next) => {
                    const option = options.find((item) => item.value === next);

                    if (option) {
                        onChange?.(option.value);
                    }
                }}
                name={name}
                required={required}
                disabled={disabled}
                orientation={orientation}
                className={cn(
                    'flex',
                    orientation === 'vertical'
                        ? 'flex-col'
                        : 'flex-wrap gap-x-6',
                )}
            >
                {options.map((option) => {
                    const optionId = `${id}-${option.value}`;

                    return (
                        <div key={option.value} className="flex flex-col">
                            <div className="relative flex min-h-touch items-center gap-3">
                                <RadioPrimitive.Item
                                    id={optionId}
                                    value={option.value}
                                    disabled={option.disabled}
                                    className={cn(
                                        'peer group flex size-5 shrink-0 items-center justify-center rounded-full border-2 bg-surface-card transition-colors after:absolute after:inset-y-0 after:left-0 after:w-8 disabled:cursor-not-allowed disabled:border-border-default disabled:bg-surface-sunken data-[state=checked]:border-surface-primary data-[state=checked]:disabled:border-border-strong motion-reduce:transition-none',
                                        error
                                            ? 'border-border-danger'
                                            : 'border-border-control',
                                    )}
                                >
                                    <RadioPrimitive.Indicator className="size-2.5 rounded-full bg-surface-primary group-disabled:bg-text-disabled" />
                                </RadioPrimitive.Item>
                                <label
                                    htmlFor={optionId}
                                    className="flex flex-1 items-center self-stretch text-body text-text-primary peer-disabled:cursor-not-allowed peer-disabled:text-text-disabled"
                                >
                                    <span>{option.label}</span>
                                </label>
                            </div>
                            {option.hint ? (
                                <span className="-mt-2 pb-2 pl-8 text-caption-regular text-text-secondary">
                                    {option.hint}
                                </span>
                            ) : null}
                        </div>
                    );
                })}
            </RadioPrimitive.Root>
            {hint ? (
                <p
                    id={hintId}
                    className="text-caption-regular text-text-secondary"
                >
                    {hint}
                </p>
            ) : null}
            <FieldError id={errorId}>{error}</FieldError>
        </div>
    );
}
