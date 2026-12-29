// Button 43:149 (md, 44 px touch target) and Button small 43:210 (sm, dense places only).
// Types: primary, secondary, ghost, danger, ai. Loading keeps the width, shows a spinner,
// sets aria-busy, blocks clicks and keeps its own name for a screen reader. It is not `disabled` then: the browser takes the
// focus away from a button that is, and whoever works with the keyboard begins at the top of the page again.
import { Slot } from '@radix-ui/react-slot';
import { cva } from 'class-variance-authority';
import type { VariantProps } from 'class-variance-authority';
import type { LucideIcon } from 'lucide-react';
import { useId } from 'react';
import type { ComponentProps } from 'react';
import { Icon } from '@/kit/icons/icon';
import { Spinner } from '@/kit/feedback/spinner';
import { cn } from '@/lib/utils';

export const buttonVariants = cva(
    'relative inline-flex shrink-0 items-center justify-center gap-2 rounded-md whitespace-nowrap transition-colors select-none disabled:cursor-not-allowed aria-disabled:cursor-not-allowed motion-reduce:transition-none',
    {
        variants: {
            variant: {
                primary:
                    'bg-surface-primary text-text-on-primary hover:bg-surface-primary-hover active:bg-surface-primary-pressed disabled:bg-surface-sunken disabled:text-text-disabled aria-busy:bg-surface-sunken aria-busy:text-text-disabled',
                secondary:
                    'border border-border-strong bg-surface-card text-text-primary hover:bg-surface-primary-subtle active:bg-surface-sunken disabled:border-border-default disabled:text-text-disabled aria-busy:border-border-default aria-busy:bg-surface-card aria-busy:text-text-disabled',
                ghost: 'text-text-link hover:bg-surface-primary-subtle active:bg-surface-sunken disabled:text-text-disabled aria-busy:bg-transparent aria-busy:text-text-disabled',
                danger: 'bg-surface-danger text-text-on-danger hover:bg-surface-danger-hover active:bg-surface-danger-pressed disabled:bg-surface-sunken disabled:text-text-disabled aria-busy:bg-surface-sunken aria-busy:text-text-disabled',
                ai: 'bg-surface-ai text-text-on-ai hover:bg-surface-ai-hover active:bg-surface-ai-hover disabled:bg-surface-sunken disabled:text-text-disabled aria-busy:bg-surface-sunken aria-busy:text-text-disabled',
            },
            size: {
                md: 'min-h-touch px-5 text-button',
                sm: 'min-h-9 px-3 text-label',
            },
            block: {
                true: 'w-full',
                false: '',
            },
        },
        defaultVariants: { variant: 'primary', size: 'md', block: false },
    },
);

export type ButtonProps = ComponentProps<'button'> &
    VariantProps<typeof buttonVariants> & {
        icon?: LucideIcon;
        loading?: boolean;
        asChild?: boolean;
    };

export function Button({
    variant,
    size,
    block,
    icon,
    loading = false,
    asChild = false,
    disabled,
    className,
    children,
    type = 'button',
    onClick,
    ...props
}: ButtonProps) {
    const labelId = useId();
    const classes = cn(buttonVariants({ variant, size, block }), className);
    // Without this the ring's "Loading" becomes part of the name. An aria-label stays the name.
    const namedByLabel = loading && props['aria-label'] === undefined;

    if (asChild) {
        return (
            <Slot className={classes} onClick={onClick} {...props}>
                {children}
            </Slot>
        );
    }

    return (
        <button
            type={type}
            className={classes}
            disabled={disabled === true && !loading}
            aria-disabled={loading || undefined}
            aria-busy={loading || undefined}
            onClick={
                loading
                    ? (event) => {
                          // Enter in a field of its form presses it too.
                          event.preventDefault();
                          event.stopPropagation();
                      }
                    : onClick
            }
            aria-labelledby={namedByLabel ? labelId : undefined}
            {...props}
        >
            {loading ? (
                <span className="absolute inset-0 flex items-center justify-center">
                    <Spinner size="sm" />
                </span>
            ) : null}
            <span
                id={labelId}
                className={cn(
                    'inline-flex items-center gap-2',
                    // Not `invisible`: that takes the words away from a screen reader too.
                    loading && 'opacity-0',
                )}
            >
                {icon ? (
                    <Icon icon={icon} size={size === 'sm' ? 'sm' : 'md'} />
                ) : null}
                {children}
            </span>
        </button>
    );
}
