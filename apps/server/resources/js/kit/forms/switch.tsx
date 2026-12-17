// Switch 45:251: Off, On x Default, Disabled. For settings that act at once (Figma: "use a Switch
// for instant settings, a Checkbox for choices confirmed with a button"). Radix underneath
// (role="switch", Space toggles); the label is part of the 44 px row.
import * as SwitchPrimitive from '@radix-ui/react-switch';
import { useId } from 'react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

export function Switch({
    label,
    hint,
    checked,
    defaultChecked,
    onCheckedChange,
    disabled = false,
    name,
    value,
    id: givenId,
    className,
}: {
    label: ReactNode;
    hint?: ReactNode;
    checked?: boolean;
    defaultChecked?: boolean;
    onCheckedChange?: (checked: boolean) => void;
    disabled?: boolean;
    name?: string;
    value?: string;
    id?: string;
    className?: string;
}) {
    const autoId = useId();
    const id = givenId ?? `switch-${autoId}`;
    const hintId = hint ? `${id}-hint` : undefined;

    return (
        <div
            className={cn(
                'flex min-h-touch items-center justify-between gap-4',
                className,
            )}
        >
            <span className="flex flex-col">
                <label
                    htmlFor={id}
                    className={cn(
                        'text-body text-text-primary',
                        disabled && 'cursor-not-allowed text-text-disabled',
                    )}
                >
                    {label}
                </label>
                {hint ? (
                    <span
                        id={hintId}
                        className="text-caption-regular text-text-secondary"
                    >
                        {hint}
                    </span>
                ) : null}
            </span>
            <SwitchPrimitive.Root
                id={id}
                checked={checked}
                defaultChecked={defaultChecked}
                onCheckedChange={onCheckedChange}
                disabled={disabled}
                name={name}
                value={value}
                aria-describedby={hintId}
                className="relative inline-flex h-6 w-10 shrink-0 items-center rounded-full bg-surface-control-off p-0.5 transition-colors disabled:cursor-not-allowed disabled:bg-surface-sunken data-[state=checked]:bg-surface-primary data-[state=checked]:disabled:bg-surface-control-on-disabled motion-reduce:transition-none"
            >
                <SwitchPrimitive.Thumb className="block size-5 rounded-full bg-surface-control-thumb shadow-card transition-transform data-[state=checked]:translate-x-4 motion-reduce:transition-none" />
            </SwitchPrimitive.Root>
        </div>
    );
}
