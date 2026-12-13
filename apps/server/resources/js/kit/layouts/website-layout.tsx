// WebsiteLayout (WB-01, plan-WP-06 decision 22): the public pages, Bangla first, top menu and no
// sidebar (CR-15), language and low-data switches in the top bar, the dark footer. No ad pixels
// and no third-party request (BR-09). The page renders its own <Head title>.
import type { ReactNode } from 'react';
import { SkipLink } from '@/kit/navigation/bars';
import type { FooterColumn } from '@/kit/navigation/website-footer';
import { WebsiteFooter } from '@/kit/navigation/website-footer';
import {
    websiteFooterColumns,
    websiteLinks,
} from '@/kit/navigation/website-links';
import type { TopLink } from '@/kit/navigation/top-bars';
import { WebsiteTopBar } from '@/kit/navigation/top-bars';
import { LayoutBanners, ToastRegionSlot } from './slots';

export function WebsiteLayout({
    links = websiteLinks,
    footerColumns = websiteFooterColumns,
    signInHref,
    bookHref,
    banner,
    children,
}: {
    links?: readonly TopLink[];
    footerColumns?: readonly FooterColumn[];
    signInHref?: string;
    bookHref?: string;
    banner?: ReactNode;
    children: ReactNode;
}) {
    return (
        <div className="flex min-h-svh flex-col bg-surface-page">
            <SkipLink />
            <WebsiteTopBar
                links={links}
                signInHref={signInHref}
                bookHref={bookHref}
            />
            <LayoutBanners>{banner}</LayoutBanners>
            <main id="main" tabIndex={-1} className="flex-1 outline-none">
                {children}
            </main>
            <WebsiteFooter columns={footerColumns} />
            <ToastRegionSlot />
        </div>
    );
}
