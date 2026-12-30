// The page states every list and page shows (spec/06 F, E, L, X, P + offline). A file of its own: the pages of the
// website load slots.tsx.
import type { ReactNode } from 'react';
import { StateBlock } from '@/kit/feedback/state-block';
import type { PartialReason } from '@/kit/feedback/state-block';

export type PageState =
    | 'filled'
    | 'empty'
    | 'loading'
    | 'error'
    | 'partial'
    | 'offline';

export const pageStates: readonly PageState[] = [
    'filled',
    'empty',
    'loading',
    'error',
    'partial',
    'offline',
];

/**
 * The page body for one state: `filled` shows the children; the others the matching StateBlock.
 * `partial` shows the reason block above the children (the page still works in part).
 */
export function PageStateBlock({
    state,
    partialReason = 'offline_cached',
    onRetry,
    emptyAction,
    children,
}: {
    state: PageState;
    partialReason?: PartialReason;
    onRetry?: () => void;
    emptyAction?: ReactNode;
    children: ReactNode;
}) {
    switch (state) {
        case 'filled':
            return children;
        case 'empty':
            return <StateBlock kind="empty" action={emptyAction} />;
        case 'loading':
            return <StateBlock kind="loading" skeleton="card" />;
        case 'error':
            return <StateBlock kind="error" onRetry={onRetry} />;
        case 'partial':
            return (
                <div className="flex flex-col gap-6">
                    <StateBlock kind="partial" reason={partialReason} />
                    {children}
                </div>
            );
        case 'offline':
            return <StateBlock kind="offline" />;
    }
}
