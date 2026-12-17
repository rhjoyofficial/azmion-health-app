// Skeleton 52:1324: list row, card, text block. Hidden from screen readers; the surrounding
// StateBlock (or aria-busy on the region) says that content is loading.
import { cn } from '@/lib/utils';

function Bone({ className }: { className?: string }) {
    return (
        <span
            className={cn(
                'block animate-pulse rounded-sm bg-surface-sunken motion-reduce:animate-none',
                className,
            )}
        />
    );
}

export function Skeleton({
    variant = 'text',
    lines = 3,
    className,
}: {
    variant?: 'row' | 'card' | 'text';
    lines?: number;
    className?: string;
}) {
    if (variant === 'row') {
        return (
            <span
                aria-hidden
                className={cn('flex items-center gap-3 py-3', className)}
            >
                <Bone className="size-10 rounded-full" />
                <span className="flex flex-1 flex-col gap-2">
                    <Bone className="h-4 w-2/5" />
                    <Bone className="h-3 w-3/5" />
                </span>
            </span>
        );
    }

    if (variant === 'card') {
        return (
            <span
                aria-hidden
                className={cn(
                    'flex flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-4',
                    className,
                )}
            >
                <Bone className="h-5 w-1/2" />
                <Bone className="h-4 w-full" />
                <Bone className="h-4 w-4/5" />
            </span>
        );
    }

    return (
        <span aria-hidden className={cn('flex flex-col gap-2', className)}>
            {Array.from({ length: lines }, (_, index) => (
                <Bone
                    key={index}
                    className={cn(
                        'h-4',
                        index === lines - 1 ? 'w-3/5' : 'w-full',
                    )}
                />
            ))}
        </span>
    );
}
