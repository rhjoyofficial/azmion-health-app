// SegmentedControl 45:273: 2 or 3 options, one chosen. A Radix radio group underneath: arrow keys
// move and choose, Tab enters and leaves the group as one stop.
import * as RadioGroup from '@radix-ui/react-radio-group';
import type { LucideIcon } from 'lucide-react';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

export type SegmentOption<T extends string> = {
    value: T;
    label: string;
    icon?: LucideIcon;
    disabled?: boolean;
};

export function SegmentedControl<T extends string>({
    label,
    value,
    onChange,
    options,
    disabled = false,
    className,
}: {
    /** The group's name for screen readers (there is no visible label in 45:273). */
    label: string;
    value: T;
    onChange: (value: T) => void;
    options: SegmentOption<T>[];
    disabled?: boolean;
    className?: string;
}) {
    return (
        <RadioGroup.Root
            aria-label={label}
            value={value}
            onValueChange={(next) => {
                const option = options.find((item) => item.value === next);

                if (option) {
                    onChange(option.value);
                }
            }}
            disabled={disabled}
            orientation="horizontal"
            className={cn(
                'inline-flex rounded-md bg-surface-sunken p-1',
                className,
            )}
        >
            {options.map((option) => (
                <RadioGroup.Item
                    key={option.value}
                    value={option.value}
                    disabled={option.disabled}
                    className="inline-flex min-h-9 flex-1 items-center justify-center gap-1.5 rounded-sm px-3 text-label text-text-secondary transition-colors hover:text-text-primary disabled:cursor-not-allowed disabled:text-text-disabled data-[state=checked]:bg-surface-card data-[state=checked]:text-text-primary data-[state=checked]:shadow-card motion-reduce:transition-none"
                >
                    {option.icon ? <Icon icon={option.icon} size="sm" /> : null}
                    {option.label}
                </RadioGroup.Item>
            ))}
        </RadioGroup.Root>
    );
}
