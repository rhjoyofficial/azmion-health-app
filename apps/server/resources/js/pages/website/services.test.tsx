// WB-02, the services, and the pages of the CMS (plan-WP-10 decisions 17, 20 and 29).
import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { siteContentProps } from '@/kit/test/site-fixtures-content';
import { describeSitePage, main, showSitePage } from '@/kit/test/site-page';
import CmsPage from './cms-page';
import Services from './services';

describeSitePage(Services, 'services');
describeSitePage(CmsPage, 'cms-page');

const props = siteContentProps('en').services;

describe('services', () => {
    it('one section for each, with the anchor the home page links to', () => {
        showSitePage(Services, 'services');

        for (const service of props.services) {
            const section = document.getElementById(service.slug)!;
            expect(
                within(section).getByRole('heading', {
                    level: 2,
                    name: service.title,
                }),
            ).toBeVisible();
            expect(within(section).getAllByRole('img')).toHaveLength(1);
        }
    });

    it('a service without a photo keeps its words, and no block is lost', () => {
        const [first] = props.services;
        showSitePage(Services, 'services', {
            props: {
                services: [
                    {
                        ...first!,
                        blocks: [
                            {
                                type: 'image',
                                url: null,
                                width: null,
                                height: null,
                                copies: [],
                                alt: '',
                                caption: null,
                                missing: 'gone',
                            },
                            {
                                type: 'heading',
                                level: 2,
                                text: 'Before the call',
                            },
                            ...first!.blocks.slice(1),
                        ],
                    },
                ],
            },
        });

        expect(
            screen.getByText('This picture is no longer available'),
        ).toBeVisible();
        expect(
            screen.getByRole('heading', { level: 3, name: 'Before the call' }),
        ).toBeVisible();
        expect(main().queryAllByRole('img')).toEqual([]);
    });

    it('no intro: the built-in heading; no service: the empty state with a way on', () => {
        showSitePage(Services, 'services', {
            props: { intro: null, services: [] },
        });

        expect(
            screen.getByRole('heading', { level: 1, name: 'Services' }),
        ).toBeVisible();
        expect(
            screen.getByText('The list of services is being prepared'),
        ).toBeVisible();
        expect(
            main().getByRole('link', { name: 'Find a doctor' }),
        ).toHaveAttribute('href', '/en/doctors');
    });
});

describe('a page of the CMS', () => {
    it('shows its title, its lead sentence and its blocks', () => {
        showSitePage(CmsPage, 'cms-page');
        const page = siteContentProps('en')['cms-page'];

        expect(
            screen.getByRole('heading', { level: 1, name: page.title }),
        ).toBeVisible();
        expect(screen.getByText(page.summary!)).toBeVisible();
        expect(main().getAllByRole('list')[0]!.tagName).toBe('OL');
        expect(
            main().getByRole('link', { name: 'Find a doctor' }),
        ).toBeVisible();
    });

    it('the sign-up of doctors only where the server sends it', () => {
        const { unmount } = showSitePage(CmsPage, 'cms-page');
        expect(screen.queryByText('Join as a doctor')).toBeNull();
        unmount();

        showSitePage(CmsPage, 'cms-page', {
            props: { doctorSignUpHref: '/doctor/sign-up' },
        });
        expect(
            screen.getByRole('link', { name: 'Join as a doctor' }),
        ).toHaveAttribute('href', '/doctor/sign-up');
    });
});
