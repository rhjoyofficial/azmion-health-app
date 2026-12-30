// The frame of the public website (plan-WP-10 decisions 5, 6, 9, 19): it needs only the shared props a
// site page really gets, passes on what the server made, and never offers a POST.
import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { siteProps } from '@/kit/test/site-props';
import { SiteShell } from './site-shell';

const hrefsOf = (region: HTMLElement) =>
    within(region)
        .getAllByRole('link')
        .map((link) => link.getAttribute('href'));

describe.each(['bn', 'en'] as const)('SiteShell, %s', (locale) => {
    const other = locale === 'bn' ? 'en' : 'bn';

    it('without a frame: fixed pages, and the home page of the other language', async () => {
        setPageProps(siteProps(locale), `/${locale}`);
        const { container } = renderKit(
            <SiteShell>
                <h1>Page</h1>
            </SiteShell>,
            { locale },
        );

        expect(hrefsOf(screen.getByRole('banner'))).toEqual([
            `/${locale}`,
            `/${locale}/doctors`,
            `/${locale}/services`,
            `/${locale}/faq`,
            `/${locale}/blog`,
            `/${other}`,
            '/app/sign-in',
            `/${locale}/doctors`,
        ]);
        expect(
            within(screen.getByRole('main')).getByRole('heading', { level: 1 }),
        ).toHaveTextContent('Page');
        await expectNoAxeViolations(container);
    });

    it('with a frame: the links of the server, and the banner under the top bar', () => {
        setPageProps(siteProps(locale), `/${locale}/faq`);
        renderKit(
            <SiteShell
                frame={{
                    homeHref: `/${locale}`,
                    menu: [
                        {
                            href: `/${locale}/perks`,
                            labelKey: 'nav.website.perks',
                        },
                    ],
                    footer: [],
                    languageHrefs: { bn: '/bn/faq', en: '/en/faq' },
                    signInHref: '/app/sign-in',
                    bookHref: '/app',
                    supportPhone: null,
                }}
                banner={<p>Sample banner</p>}
            >
                <h1>Page</h1>
            </SiteShell>,
            { locale },
        );

        expect(hrefsOf(screen.getByRole('banner'))).toEqual([
            `/${locale}`,
            `/${locale}/perks`,
            `/${other}/faq`,
            '/app/sign-in',
            '/app',
        ]);
        expect(screen.getByText('Sample banner')).toBeInTheDocument();
    });
});

it('has no button that changes the language: the website has no session for a POST', () => {
    setPageProps(siteProps('en'), '/en');
    renderKit(
        <SiteShell>
            <h1>Page</h1>
        </SiteShell>,
    );

    expect(
        screen.queryByRole('button', { name: /বাংলা|English/ }),
    ).not.toBeInTheDocument();
});
