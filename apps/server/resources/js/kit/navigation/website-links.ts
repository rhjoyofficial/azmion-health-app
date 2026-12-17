// The website menu and footer links of Figma 50:1211 and 55:1594. ASSUMPTION: these paths until
// WP-10 builds the pages and moves the menu and footer content into the CMS.
import type { FooterColumn } from './website-footer';
import type { TopLink } from './top-bars';

export const websiteLinks: readonly TopLink[] = [
    { href: '/doctors', labelKey: 'nav.website.find_doctor' },
    { href: '/how-it-works', labelKey: 'nav.website.how_it_works' },
    { href: '/perks', labelKey: 'nav.website.perks' },
    { href: '/for-doctors', labelKey: 'nav.website.for_doctors' },
    { href: '/help', labelKey: 'nav.website.help' },
];

export const websiteFooterColumns: readonly FooterColumn[] = [
    {
        titleKey: 'nav.footer.col.service',
        links: [
            { href: '/doctors', labelKey: 'nav.website.find_doctor' },
            { href: '/how-it-works', labelKey: 'nav.website.how_it_works' },
            { href: '/prices', labelKey: 'nav.footer.prices' },
            { href: '/perks', labelKey: 'nav.website.perks' },
        ],
    },
    {
        titleKey: 'nav.footer.col.company',
        links: [
            { href: '/about', labelKey: 'nav.footer.about' },
            { href: '/for-doctors', labelKey: 'nav.website.for_doctors' },
            { href: '/partners', labelKey: 'nav.footer.partners' },
            { href: '/careers', labelKey: 'nav.footer.careers' },
        ],
    },
    {
        titleKey: 'nav.footer.col.help',
        links: [
            { href: '/help', labelKey: 'nav.footer.help_centre' },
            { href: '/contact', labelKey: 'nav.footer.contact' },
            { href: '/verify', labelKey: 'nav.footer.verify_rx' },
        ],
    },
    {
        titleKey: 'nav.footer.col.legal',
        links: [
            { href: '/legal/terms', labelKey: 'nav.footer.terms' },
            { href: '/legal/privacy', labelKey: 'nav.footer.privacy' },
            { href: '/legal/refund', labelKey: 'nav.footer.refund' },
        ],
    },
];
