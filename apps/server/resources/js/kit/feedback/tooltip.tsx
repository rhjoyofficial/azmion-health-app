// Tooltip (starter Radix tooltip, kit type): shows on hover and on keyboard focus, Escape hides it.
// A tooltip only repeats or explains; never put the only copy of something important in it.
// Self-contained (own provider), so it works outside the app shell and in tests.
import type { ReactElement } from 'react';
import {
    Tooltip as TooltipRoot,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';

export function Tooltip({
    label,
    side = 'top',
    children,
}: {
    label: string;
    side?: 'top' | 'right' | 'bottom' | 'left';
    /** One focusable element (a button or a link). */
    children: ReactElement;
}) {
    return (
        <TooltipProvider delayDuration={300}>
            <TooltipRoot>
                <TooltipTrigger asChild>{children}</TooltipTrigger>
                <TooltipContent side={side} className="text-caption-regular">
                    {label}
                </TooltipContent>
            </TooltipRoot>
        </TooltipProvider>
    );
}
