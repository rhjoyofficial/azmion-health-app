// IconButton 43:291: Filled, Tonal, Ghost, Danger. `label` is required (an icon alone has no
// name); it becomes aria-label and the tooltip text. Always 44 x 44 (size/touch-min).
import { cva } from 'class-variance-authority';
import type { VariantProps } from 'class-variance-authority';
import type { LucideIcon } from 'lucide-react';
import type { ComponentProps } from 'react';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

export const iconButtonVariants = cva(
    'inline-flex size-touch shrink-0 items-center justify-center rounded-full transition-colors disabled:cursor-not-allowed motion-reduce:transition-none',
    {
        variants: {
            variant: {
                filled: 'bg-surface-primary text-text-on-primary hover:bg-primary-700 active:bg-primary-800 disabled:bg-surface-sunken disabled:text-text-disabled',
                tonal: 'bg-surface-primary-subtle text-text-link hover:bg-primary-100 active:bg-primary-200 disabled:bg-surface-sunken disabled:text-text-disabled',
                ghost: 'text-icon-default hover:bg-surface-sunken active:bg-surface-sunken disabled:text-text-disabled',
                danger: 'bg-surface-danger-subtle text-text-danger hover:bg-danger-100 active:bg-danger-100 disabled:bg-surface-sunken disabled:text-text-disabled',
            },
        },
        defaultVariants: { variant: 'ghost' },
    },
);

export type IconButtonProps = Omit<ComponentProps<'button'>, 'children'> &
    VariantProps<typeof iconButtonVariants> & {
        icon: LucideIcon;
        label: string;
        tooltip?: boolean;
    };

export function IconButton({
    icon,
    label,
    variant,
    tooltip = true,
    className,
    type = 'button',
    ...props
}: IconButtonProps) {
    const button = (
        <button
            type={type}
            aria-label={label}
            className={cn(iconButtonVariants({ variant }), className)}
            {...props}
        >
            <Icon icon={icon} />
        </button>
    );

    if (!tooltip) {
        return button;
    }

    return (
        <Tooltip>
            <TooltipTrigger asChild>{button}</TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}
