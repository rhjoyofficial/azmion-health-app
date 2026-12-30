// The frame of every page of the public website (plan-WP-10 decisions 5, 6, 9 and 19): the kit's
// WebsiteLayout with the links the server made for this page. The website has no session, so the
// language switch is always links here, never a POST. Whatever the server did not send falls back to
// the fixed pages in the language of the address, and to the home page of the other language.
import type { ReactNode } from 'react';
import { usePrefs } from '@/kit/i18n/hooks';
import { WebsiteLayout } from '@/kit/layouts/website-layout';
import type { LanguageHrefs } from '@/kit/navigation/site-switches';
import type { FooterColumn } from '@/kit/navigation/website-footer';
import type { TopLink } from '@/kit/navigation/website-top-bar';

/** The `site` prop of every page: finished addresses, made by the server (Web\Support\SiteProps). */
export type SiteShellFrame = {
    homeHref?: string;
    /** The top menu; the phone menu shows the same list. */
    menu?: readonly TopLink[];
    footer?: readonly FooterColumn[];
    /** This page in each language; the other language's home where the page has no twin. */
    languageHrefs?: LanguageHrefs;
    signInHref?: string;
    bookHref?: string;
    /** The telephone of our support; null or nothing: there is none. */
    supportPhone?: string | null;
};

const homes: LanguageHrefs = { bn: '/bn', en: '/en' };
/** Written out: the generated file of this route brings the addresses of the whole patient web with it. */
const SIGN_IN = '/app/sign-in';

export function SiteShell({
    frame = {},
    banner,
    children,
}: {
    frame?: SiteShellFrame;
    /** Under the top bar, for example the sample ribbon of the doctor pages. */
    banner?: ReactNode;
    children: ReactNode;
}) {
    const { locale } = usePrefs();

    return (
        <WebsiteLayout
            links={frame.menu}
            footerColumns={frame.footer}
            homeHref={frame.homeHref}
            signInHref={frame.signInHref ?? SIGN_IN}
            bookHref={frame.bookHref ?? `/${locale}/doctors`}
            languageHrefs={frame.languageHrefs ?? homes}
            supportPhone={frame.supportPhone}
            banner={banner}
        >
            {children}
        </WebsiteLayout>
    );
}
