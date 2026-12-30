// WebsiteLayout (WB-01, plan-WP-06 decision 22): the public pages, Bangla first, top menu and no
// sidebar (CR-15), the switches in the menu and in the dark footer. No ad pixels
// and no third-party request (BR-09). The page renders its own <Head title>. A page of the public
// website uses it through `site/site-shell.tsx`; every other page gets the fallback links.
import type { ReactNode } from 'react';
import { usePrefs } from '@/kit/i18n/hooks';
import { SkipLink } from '@/kit/navigation/bars';
import type { LanguageHrefs } from '@/kit/navigation/site-switches';
import type { FooterColumn } from '@/kit/navigation/website-footer';
import { WebsiteFooter } from '@/kit/navigation/website-footer';
import {
    websiteFooterColumns,
    websiteLinks,
} from '@/kit/navigation/website-links';
import type { TopLink } from '@/kit/navigation/website-top-bar';
import { WebsiteTopBar } from '@/kit/navigation/website-top-bar';
import { LayoutBanners } from './slots';

export function WebsiteLayout({
    links,
    footerColumns,
    homeHref,
    signInHref,
    bookHref,
    languageHrefs,
    supportPhone,
    banner,
    children,
}: {
    /** Without links and columns: the fixed pages, in the language of the user. */
    links?: readonly TopLink[];
    footerColumns?: readonly FooterColumn[];
    /** Where the logo leads; the website's home in the language of the user when absent. */
    homeHref?: string;
    signInHref?: string;
    bookHref?: string;
    /** This page in each language; the switch is then links (no session), not a POST. */
    languageHrefs?: LanguageHrefs;
    /** The telephone of our support, for the footer. */
    supportPhone?: string | null;
    banner?: ReactNode;
    children: ReactNode;
}) {
    const { locale } = usePrefs();

    return (
        // data-website: three weights of the Bangla font, not four (app.css).
        <div
            data-website=""
            className="flex min-h-svh flex-col bg-surface-page"
        >
            <SkipLink />
            <WebsiteTopBar
                links={links ?? websiteLinks(locale)}
                homeHref={homeHref ?? `/${locale}`}
                signInHref={signInHref}
                bookHref={bookHref}
                languageHrefs={languageHrefs}
            />
            <LayoutBanners>{banner}</LayoutBanners>
            <main id="main" tabIndex={-1} className="flex-1 outline-none">
                {children}
            </main>
            <WebsiteFooter
                columns={footerColumns ?? websiteFooterColumns(locale)}
                supportPhone={supportPhone}
                languageHrefs={languageHrefs}
            />
        </div>
    );
}
