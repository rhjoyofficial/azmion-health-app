// The global feedback every layout carries (the offline banner; the one toast region lives in
// KitRoot), and the page states every list and page shows (spec/06 F, E, L, X, P + offline).
import type { ReactNode } from 'react';
import { OfflineBanner } from '@/kit/feedback/banner';
import { StateBlock } from '@/kit/feedback/state-block';
import type { PartialReason } from '@/kit/feedback/state-block';

/**
 * The offline banner of every layout: an empty polite status region while online, the offline
 * Banner (spec/06 X) as soon as the browser reports no connection.
 */
export function OfflineBannerSlot() {
    return <OfflineBanner />;
}

/** Under the top bar: the offline banner, then any page banner (acting-for bar, AI unavailable ...). */
export function LayoutBanners({ children }: { children?: ReactNode }) {
    return (
        <div data-slot="layout-banners" className="flex flex-col">
            <OfflineBannerSlot />
            {children}
        </div>
    );
}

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
