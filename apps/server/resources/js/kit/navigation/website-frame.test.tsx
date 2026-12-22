// What WebsiteLayout passes on and what it falls back to (plan-WP-10 decisions 6, 19 and 34): on the
// public website the server's links and the language links; elsewhere the fixed pages in the
// language of the user and the POST switch.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { WebsiteLayout } from '@/kit/layouts/website-layout';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';

function prefs(change: Record<string, unknown> = {}) {
    return {
        locale: 'en',
        locales: ['bn', 'en'],
        digits: 'latin',
        number_grouping: 'lakh',
        large_text: false,
        low_data: false,
        theme: 'light',
        ...change,
    };
}

/** The fixed GET pages of the website (plan-WP-10, Routes), without the language. */
const FIXED = [
    '',
    '/services',
    '/faq',
    '/blog',
    '/legal',
    '/legal/consent',
    '/doctors',
];

const hrefsOf = (region: HTMLElement) =>
    within(region)
        .getAllByRole('link')
        .map((link) => link.getAttribute('href'));

beforeEach(() => {
    setPageProps({ prefs: prefs() });
});

describe.each(['bn', 'en'] as const)('fallback links, %s', (locale) => {
    it('lead to fixed pages only, in the language of the user', async () => {
        setPageProps({ prefs: prefs({ locale }) });
        const { container } = renderKit(
            <WebsiteLayout>
                <p>Page</p>
            </WebsiteLayout>,
            { locale },
        );
        const allowed = FIXED.map((path) => `/${locale}${path}`);
        const header = hrefsOf(screen.getByRole('banner'));
        const footer = hrefsOf(screen.getByRole('contentinfo')).filter(
            (href) => href !== 'tel:999',
        );

        expect(header).toEqual([
            `/${locale}`,
            `/${locale}/doctors`,
            `/${locale}/services`,
            `/${locale}/faq`,
            `/${locale}/blog`,
        ]);
        expect(footer.length).toBeGreaterThan(0);
        expect(footer.filter((href) => !allowed.includes(href!))).toEqual([]);
        await expectNoAxeViolations(container);
    });

    it('keep the POST switch of the language', () => {
        setPageProps({ prefs: prefs({ locale }) });
        renderKit(
            <WebsiteLayout>
                <p>Page</p>
            </WebsiteLayout>,
            { locale },
        );
        const other = locale === 'bn' ? 'English' : 'বাংলা';

        // The top bar and the footer.
        expect(screen.getAllByRole('button', { name: other })).toHaveLength(2);
        expect(
            screen.queryByRole('link', { name: other }),
        ).not.toBeInTheDocument();
    });
});

describe('links of the server', () => {
    const page = (
        <WebsiteLayout
            homeHref="/en"
            links={[
                { href: '/en/doctors', labelKey: 'nav.website.find_doctor' },
                { href: '/en/perks', labelKey: 'nav.website.perks' },
            ]}
            footerColumns={[
                {
                    titleKey: 'nav.footer.col.legal',
                    links: [
                        {
                            href: '/en/legal/terms',
                            labelKey: 'nav.footer.terms',
                        },
                    ],
                },
            ]}
            signInHref="/app/sign-in"
            languageHrefs={{ bn: '/bn/faq', en: '/en/faq' }}
        >
            <p>Page</p>
        </WebsiteLayout>
    );

    it('stand in the top bar and the footer, and no other', () => {
        renderKit(page);

        expect(hrefsOf(screen.getByRole('banner'))).toEqual([
            '/en',
            '/en/doctors',
            '/en/perks',
            '/bn/faq',
            '/app/sign-in',
        ]);
        const columns = screen.getByRole('navigation', { name: 'More links' });
        expect(hrefsOf(columns)).toEqual(['/en/legal/terms']);
    });

    it('lead the logo to the home address of the server, not to the fallback', () => {
        renderKit(
            <WebsiteLayout homeHref="/en/start">
                <p>Page</p>
            </WebsiteLayout>,
        );

        expect(
            within(screen.getByRole('banner')).getByRole('link', {
                name: 'Dorodi',
            }),
        ).toHaveAttribute('href', '/en/start');
    });

    it('make the language a link in the top bar, the footer and the phone menu', async () => {
        const user = userEvent.setup();
        renderKit(page);

        const links = screen.getAllByRole('link', { name: 'বাংলা' });
        expect(links.map((link) => link.getAttribute('href'))).toEqual([
            '/bn/faq',
            '/bn/faq',
        ]);
        expect(
            screen.queryByRole('button', { name: 'বাংলা' }),
        ).not.toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Open the menu' }));
        const sheet = await screen.findByRole('dialog', { name: 'Menu' });
        expect(
            within(sheet).getByRole('link', { name: 'বাংলা' }),
        ).toHaveAttribute('href', '/bn/faq');
    });
});

describe('the large-text switch', () => {
    it('stands in the footer and in the phone menu, not in the top bar', async () => {
        const user = userEvent.setup();
        renderKit(
            <WebsiteLayout>
                <p>Page</p>
            </WebsiteLayout>,
        );
        const name = { name: 'Large text' };

        expect(
            within(screen.getByRole('contentinfo')).getByRole('button', name),
        ).toBeInTheDocument();
        expect(
            within(screen.getByRole('banner')).queryByRole('button', name),
        ).not.toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Open the menu' }));
        const sheet = await screen.findByRole('dialog', { name: 'Menu' });
        expect(within(sheet).getByRole('button', name)).toBeInTheDocument();
        expect(
            within(sheet).getByRole('button', { name: 'Low data' }),
        ).toBeInTheDocument();
    });
});
