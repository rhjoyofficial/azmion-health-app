// AD-39 Pages and AD-40 Blog (plan-WP-09 decisions 42, 42a, 43): one row per slug with its bn and
// en cells, the kind, the order number on service, faq and legal rows, the legal-draft marker and
// a scheduled time; New page / New article creates both languages. Both languages, Light and
// Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CmsIndexPageProps, CmsSlugRow } from '@/types/admin-pages';
import CmsIndex from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const rows: CmsSlugRow[] = [
    {
        slug: 'about',
        kind: 'page',
        sort: 0,
        bn: {
            entryId: 'e1',
            status: 'published',
            title: 'আমাদের কথা',
            isLegalDraft: false,
            scheduledFor: null,
            editUrl: '/admin/cms/entries/e1',
        },
        en: {
            entryId: 'e2',
            status: 'draft',
            title: 'About us',
            isLegalDraft: false,
            scheduledFor: null,
            editUrl: '/admin/cms/entries/e2',
        },
    },
    {
        slug: 'booking',
        kind: 'faq',
        sort: 3,
        bn: null,
        en: {
            entryId: 'e3',
            status: 'published',
            title: 'Booking questions',
            isLegalDraft: false,
            scheduledFor: '2026-12-24T09:00:00+06:00',
            editUrl: '/admin/cms/entries/e3',
        },
    },
    {
        slug: 'terms',
        kind: 'legal',
        sort: 1,
        bn: {
            entryId: 'e4',
            status: 'published',
            title: 'শর্তাবলি',
            isLegalDraft: true,
            scheduledFor: null,
            editUrl: '/admin/cms/entries/e4',
        },
        en: {
            entryId: 'e5',
            status: 'published',
            title: 'Terms of use',
            isLegalDraft: true,
            scheduledFor: null,
            editUrl: '/admin/cms/entries/e5',
        },
    },
];

const props: CmsIndexPageProps = {
    type: 'pages',
    entries: pageOf(rows),
    kinds: ['page', 'faq', 'legal', 'service'],
    filters: { kind: null, status: null, q: null },
    actions: { create: '/admin/cms/pages' },
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/cms/pages', {
        permissions: ['admin.web_pages.edit'],
    });
});

const words = {
    en: ['FAQ', 'Legal', 'Legal draft', 'Order on the website', 'New page'],
    bn: ['প্রশ্নোত্তর', 'আইনি', 'আইনি খসড়া', 'ওয়েবসাইটে ক্রম', 'নতুন পেজ'],
} as const;

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'cms list, %s',
    (_name, look) => {
        it('has the title, the glossary words and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<CmsIndex {...props} />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: look.locale === 'en' ? 'Pages' : 'পেজ',
                }),
            ).toBeInTheDocument();

            for (const word of words[look.locale]) {
                expect(screen.getAllByText(word).length).toBeGreaterThan(0);
            }

            await expectNoAxeViolations(container);
        });
    },
);

describe('cms list', () => {
    it('links each language cell to its editor', () => {
        renderKit(<CmsIndex {...props} />);

        expect(
            screen.getAllByRole('link', { name: 'About us' })[0],
        ).toHaveAttribute('href', '/admin/cms/entries/e2');
        expect(
            screen.getAllByRole('link', { name: 'আমাদের কথা' })[0],
        ).toHaveAttribute('href', '/admin/cms/entries/e1');
    });

    it('shows the order number on faq and legal rows only, and a schedule', () => {
        renderKit(<CmsIndex {...props} />);

        const table = screen.getByRole('table');
        const booking = within(table)
            .getByText('Booking questions')
            .closest('tr')!;
        const about = within(table).getByText('About us').closest('tr')!;

        expect(within(booking).getByText('3')).toBeInTheDocument();
        expect(within(booking).getByText(/24\/12\/2026/)).toBeInTheDocument();
        expect(within(about).queryByText('0')).toBeNull();
    });

    it('the blog is titled Blog and creates an article', () => {
        renderKit(
            <CmsIndex
                {...props}
                type="posts"
                kinds={['post']}
                actions={{ create: '/admin/cms/posts' }}
            />,
        );

        expect(
            screen.getByRole('heading', { level: 1, name: 'Blog' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'New article' }),
        ).toBeInTheDocument();
    });

    it('creates both languages of a new page', async () => {
        const user = userEvent.setup();
        renderKit(<CmsIndex {...props} />);

        await user.click(screen.getByRole('button', { name: 'New page' }));
        await user.selectOptions(screen.getByLabelText(/^Kind/), 'service');
        await user.type(screen.getByLabelText(/^Web address/), 'home-visits');
        await user.type(screen.getByLabelText(/^Title in Bangla/), 'বাড়িতে সেবা');
        await user.type(
            screen.getByLabelText(/^Title in English/),
            'Home visits',
        );
        await user.click(screen.getByRole('button', { name: 'Create' }));

        expect(post).toHaveBeenCalledWith(
            '/admin/cms/pages',
            {
                kind: 'service',
                slug: 'home-visits',
                titleBn: 'বাড়িতে সেবা',
                titleEn: 'Home visits',
            },
            expect.any(Object),
        );
    });

    // The answer is the page of what was just made: it opens at its top.
    it('another page that comes opens at its top', async () => {
        const user = userEvent.setup();
        renderKit(<CmsIndex {...props} />);
        await user.click(screen.getByRole('button', { name: 'New page' }));
        await user.selectOptions(screen.getByLabelText(/^Kind/), 'service');
        await user.type(screen.getByLabelText(/^Web address/), 'home-visits');
        await user.type(screen.getByLabelText(/^Title in Bangla/), 'সেবা');
        await user.type(screen.getByLabelText(/^Title in English/), 'Visits');
        await user.click(screen.getByRole('button', { name: 'Create' }));
        const { preserveScroll } = post.mock.calls.at(-1)![2]!;

        expect(
            (preserveScroll as (page: object) => boolean)({
                component: 'admin/cms/edit',
                props: {},
            }),
        ).toBe(false);
    });

    it('refuses a web address outside the pattern and says the meaningful words', async () => {
        const user = userEvent.setup();
        renderKit(<CmsIndex {...props} />);

        await user.click(screen.getByRole('button', { name: 'New page' }));
        expect(
            screen.getByText(
                'These addresses have a meaning on the website: home, services, how-it-works, for-doctors, perks, about, prices, careers.',
            ),
        ).toBeInTheDocument();
        await user.type(screen.getByLabelText(/^Web address/), 'About Us');
        await user.type(screen.getByLabelText(/^Title in Bangla/), 'ক');
        await user.type(screen.getByLabelText(/^Title in English/), 'A');
        await user.click(screen.getByRole('button', { name: 'Create' }));

        expect(
            screen.getByText(
                'Use small letters, digits and single dashes only, for example how-it-works.',
            ),
        ).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it('shows the empty state', () => {
        renderKit(<CmsIndex {...props} entries={pageOf([])} />);

        expect(screen.getByText('No pages yet')).toBeInTheDocument();
    });
});
