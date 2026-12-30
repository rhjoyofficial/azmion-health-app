// The global feedback every layout carries: the offline banner (the one toast region lives in KitRoot).
import type { ReactNode } from 'react';
import { OfflineBanner } from '@/kit/feedback/banner';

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
