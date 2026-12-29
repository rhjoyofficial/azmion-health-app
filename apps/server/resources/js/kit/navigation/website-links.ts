// The menu and footer links of the pages that use WebsiteLayout outside the public website's own
// routes (the freeze page, the sign-in steps, the dev gallery; plan-WP-10 decision 19): fixed
// routes only, in the language of the user. A page of the public website gets its links from the
// server (Web\Support\SiteLinks), which also knows which CMS pages are live.
import type { Locale } from '@/types/ui-kit';
import type { FooterColumn } from './website-footer';
import type { TopLink } from './website-top-bar';

export function websiteLinks(locale: Locale): readonly TopLink[] {
    return [
        { href: `/${locale}/doctors`, labelKey: 'nav.website.find_doctor' },
        { href: `/${locale}/services`, labelKey: 'nav.website.services' },
        { href: `/${locale}/faq`, labelKey: 'nav.website.faq' },
        { href: `/${locale}/blog`, labelKey: 'nav.website.blog' },
    ];
}

export function websiteFooterColumns(locale: Locale): readonly FooterColumn[] {
    return [
        {
            titleKey: 'nav.footer.col.service',
            links: [
                {
                    href: `/${locale}/doctors`,
                    labelKey: 'nav.website.find_doctor',
                },
                {
                    href: `/${locale}/services`,
                    labelKey: 'nav.website.services',
                },
            ],
        },
        {
            titleKey: 'nav.footer.col.help',
            links: [
                { href: `/${locale}/faq`, labelKey: 'nav.website.faq' },
                { href: `/${locale}/blog`, labelKey: 'nav.website.blog' },
            ],
        },
        {
            titleKey: 'nav.footer.col.legal',
            links: [
                { href: `/${locale}/legal`, labelKey: 'nav.footer.legal' },
                {
                    href: `/${locale}/legal/consent`,
                    labelKey: 'nav.footer.consent',
                },
            ],
        },
    ];
}
