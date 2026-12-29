// Checkbox 45:210: Off, On, Mixed x Default, Focus, Disabled, Error. Radix underneath (keyboard,
// aria-checked="mixed"); the label is part of the control. The whole 44 px row
// is the click target: the box has an area over the left end of the row (`after:`), the label is as high and as wide as the rest.
import * as CheckboxPrimitive from '@radix-ui/react-checkbox';
import { Check, Minus } from 'lucide-react';
import { useId } from 'react';
import type { ReactNode } from 'react';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import { FieldError } from './form-field';

export type CheckedState = boolean | 'indeterminate';

export function Checkbox({
    label,
    hint,
    error,
    checked,
    defaultChecked,
    onCheckedChange,
    disabled = false,
    required = false,
    name,
    value,
    id: givenId,
    className,
}: {
    label: ReactNode;
    hint?: ReactNode;
    error?: string;
    checked?: CheckedState;
    defaultChecked?: CheckedState;
    onCheckedChange?: (checked: CheckedState) => void;
    disabled?: boolean;
    required?: boolean;
    name?: string;
    value?: string;
    id?: string;
    className?: string;
}) {
    const autoId = useId();
    const id = givenId ?? `checkbox-${autoId}`;
    const hintId = hint ? `${id}-hint` : undefined;
    const errorId = error ? `${id}-error` : undefined;

    return (
        <div className={cn('flex flex-col gap-1', className)}>
            <div className="relative flex min-h-touch items-center gap-3">
                <CheckboxPrimitive.Root
                    id={id}
                    name={name}
                    value={value}
                    checked={checked}
                    defaultChecked={defaultChecked}
                    onCheckedChange={onCheckedChange}
                    disabled={disabled}
                    required={required}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={
                        [hintId, errorId].filter(Boolean).join(' ') || undefined
                    }
                    className="peer flex size-5 shrink-0 items-center justify-center rounded-xs border-2 border-border-control bg-surface-card text-text-on-primary transition-colors after:absolute after:inset-y-0 after:left-0 after:w-8 disabled:cursor-not-allowed disabled:border-border-default disabled:bg-surface-sunken aria-invalid:border-border-danger data-[state=checked]:border-surface-primary data-[state=checked]:bg-surface-primary data-[state=indeterminate]:border-surface-primary data-[state=indeterminate]:bg-surface-primary motion-reduce:transition-none"
                >
                    <CheckboxPrimitive.Indicator className="group flex items-center justify-center">
                        <Icon
                            icon={Check}
                            size="sm"
                            className="group-data-[state=indeterminate]:hidden"
                        />
                        <Icon
                            icon={Minus}
                            size="sm"
                            className="hidden group-data-[state=indeterminate]:block"
                        />
                    </CheckboxPrimitive.Indicator>
                </CheckboxPrimitive.Root>
                <label
                    htmlFor={id}
                    className="flex flex-1 items-center self-stretch text-body text-text-primary peer-disabled:cursor-not-allowed peer-disabled:text-text-disabled"
                >
                    <span>{label}</span>
                </label>
            </div>
            {hint ? (
                <p
                    id={hintId}
                    className="pl-8 text-caption-regular text-text-secondary"
                >
                    {hint}
                </p>
            ) : null}
            <FieldError id={errorId} className="pl-8">
                {error}
            </FieldError>
        </div>
    );
}
