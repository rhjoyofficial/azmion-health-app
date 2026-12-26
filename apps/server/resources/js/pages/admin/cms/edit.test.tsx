// The CMS editor of AD-39 / AD-40 (plan-WP-09 decisions 39 to 44): the draft (title, summary,
// blocks, SEO), Save draft on the version it was based on, the preview, the versions with
// Restore, Publish now / at a time / as final, Unpublish, the legal-draft flag and the order on
// the website. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { fireEvent, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CmsEditPageProps } from '@/types/admin-pages';
import CmsEdit from './edit';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const props: CmsEditPageProps = {
    entry: {
        id: 'e5',
        kind: 'legal',
        slug: 'terms',
        locale: 'en',
        status: 'published',
        isLegalDraft: true,
        sort: 1,
        version: 'W/"e5-1"',
        publishedVersionNo: 2,
        scheduledVersionNo: null,
        scheduledFor: null,
    },
    sibling: {
        locale: 'bn',
        entryId: 'e4',
        editUrl: '/admin/cms/entries/e4',
    },
    draft: {
        versionNo: 3,
        title: 'Terms of use',
        summary: 'The rules of the service.',
        blocks: [
            { type: 'heading', level: 2, text: 'Who may use Dorodi' },
            { type: 'paragraph', spans: [{ text: 'Anyone over 18.' }] },
        ],
        seo: { title: 'Terms', description: null },
    },
    versions: [
        {
            id: 'v3',
            versionNo: 3,
            editedBy: 'Tania Akter',
            createdAt: '2026-12-18T10:00:00+06:00',
            isPublished: false,
            isScheduled: false,
            restoreUrl: '/admin/cms/entries/e5/restore/v3',
        },
        {
            id: 'v2',
            versionNo: 2,
            editedBy: 'Tania Akter',
            createdAt: '2026-12-10T10:00:00+06:00',
            isPublished: true,
            isScheduled: false,
            restoreUrl: '/admin/cms/entries/e5/restore/v2',
        },
    ],
    canPublishAsFinal: true,
    canClearLegalDraft: true,
    imageDeleteUrls: {},
    topics: null,
    actions: {
        saveVersion: '/admin/cms/entries/e5/versions',
        publish: '/admin/cms/entries/e5/publish',
        unpublish: '/admin/cms/entries/e5/unpublish',
        legalDraft: '/admin/cms/entries/e5/legal-draft',
        order: '/admin/cms/entries/e5/order',
        uploadImage: '/admin/cms/images',
        history: '/admin/cms/e5/history',
        back: '/admin/cms/pages',
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/cms/entries/e5', {
        permissions: ['admin.web_pages.edit', 'settings.edit'],
    });
});

const words = {
    en: [
        'Save draft',
        'Publish now',
        'Publish at a time',
        'Unpublish',
        'Legal draft',
        'Version 3',
        'Restore this version',
        'Publish as final',
        'Preview',
        'Order on the website',
    ],
    bn: [
        'খসড়া সংরক্ষণ',
        'এখনই প্রকাশ',
        'নির্দিষ্ট সময়ে প্রকাশ',
        'প্রকাশ বন্ধ',
        'আইনি খসড়া',
        'সংস্করণ 3',
        'এই সংস্করণ ফিরিয়ে আনুন',
        'চূড়ান্ত হিসেবে প্রকাশ করুন',
        'প্রিভিউ',
        'ওয়েবসাইটে ক্রম',
    ],
} as const;

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'cms editor, %s',
    (_name, look) => {
        it('has the editor, the glossary words and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<CmsEdit {...props} />, {
                locale: look.locale,
            });

            expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
                'Terms of use',
            );

            for (const word of words[look.locale]) {
                expect(screen.getAllByText(word).length).toBeGreaterThan(0);
            }

            await expectNoAxeViolations(container);
        });
    },
);

describe('cms editor', () => {
    it('saves a new version on the version it was based on', async () => {
        const user = userEvent.setup();
        renderKit(<CmsEdit {...props} />);

        const title = screen.getByLabelText(/^Title/);
        await user.clear(title);
        await user.type(title, 'Terms of service');
        await user.click(screen.getByRole('button', { name: 'Save draft' }));

        expect(post).toHaveBeenCalledWith(
            '/admin/cms/entries/e5/versions',
            {
                title: 'Terms of service',
                summary: 'The rules of the service.',
                blocks: props.draft.blocks,
                seo: { title: 'Terms', description: null },
                basedOnVersion: 3,
            },
            expect.any(Object),
        );
    });

    it('shows the preview of the blocks as text', () => {
        renderKit(<CmsEdit {...props} />);

        const preview = screen.getByRole('region', { name: 'Preview' });
        expect(
            within(preview).getByRole('heading', {
                name: 'Who may use Dorodi',
            }),
        ).toBeInTheDocument();
    });

    it('publishes the newest version now', async () => {
        const user = userEvent.setup();
        renderKit(<CmsEdit {...props} />);

        await user.click(screen.getByRole('button', { name: 'Publish now' }));

        expect(post).toHaveBeenCalledWith(
            '/admin/cms/entries/e5/publish',
            { versionId: 'v3' },
            expect.any(Object),
        );
    });

    it('publishes at a time in Dhaka', async () => {
        const user = userEvent.setup();
        renderKit(<CmsEdit {...props} />);

        fireEvent.change(screen.getByLabelText(/^Publish on/), {
            target: { value: '2026-12-24T09:00' },
        });
        await user.click(
            screen.getByRole('button', { name: 'Publish at a time' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/cms/entries/e5/publish',
            { versionId: 'v3', scheduledFor: '2026-12-24 09:00' },
            expect.any(Object),
        );
    });

    it('publishes a legal text as final', async () => {
        const user = userEvent.setup();
        renderKit(<CmsEdit {...props} />);

        await user.click(
            screen.getByRole('button', { name: 'Publish as final' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/cms/entries/e5/publish',
            { versionId: 'v3', asFinal: true },
            expect.any(Object),
        );
    });

    it('hides Publish as final without the right', () => {
        renderKit(
            <CmsEdit
                {...props}
                canPublishAsFinal={false}
                canClearLegalDraft={false}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'Publish as final' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Mark as final text' }),
        ).toBeNull();
    });

    it('unpublishes and restores an old version', async () => {
        const user = userEvent.setup();
        renderKit(<CmsEdit {...props} />);

        await user.click(screen.getByRole('button', { name: 'Unpublish' }));
        expect(post).toHaveBeenCalledWith(
            '/admin/cms/entries/e5/unpublish',
            {},
            expect.any(Object),
        );

        await user.click(
            screen.getAllByRole('button', { name: 'Restore this version' })[1]!,
        );
        expect(post).toHaveBeenCalledWith(
            '/admin/cms/entries/e5/restore/v2',
            {},
            expect.any(Object),
        );
    });

    it('clears the legal-draft flag with a reason', async () => {
        const user = userEvent.setup();
        renderKit(<CmsEdit {...props} />);

        await user.click(
            screen.getByRole('button', { name: 'Mark as final text' }),
        );
        const dialog = screen.getByRole('alertdialog');
        await user.type(
            within(dialog).getByRole('textbox'),
            'Checked by the admin',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Mark as final text' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/cms/entries/e5/legal-draft',
            {
                set: false,
                reason: 'Checked by the admin',
                version: 'W/"e5-1"',
            },
            expect.any(Object),
        );
    });

    it('saves the order on the website with the row version and no reason', async () => {
        const user = userEvent.setup();
        renderKit(<CmsEdit {...props} />);

        const order = screen.getByLabelText(/^Order on the website/);
        await user.clear(order);
        await user.type(order, '5');
        await user.click(screen.getByRole('button', { name: 'Save order' }));

        expect(visit).toHaveBeenCalledWith(
            '/admin/cms/entries/e5/order',
            expect.objectContaining({
                method: 'patch',
                data: { sort: 5, version: 'W/"e5-1"' },
            }),
        );
    });

    it('links the other language and the history', () => {
        renderKit(<CmsEdit {...props} />);

        expect(screen.getByRole('link', { name: 'বাংলা' })).toHaveAttribute(
            'href',
            '/admin/cms/entries/e4',
        );
        expect(screen.getByRole('link', { name: 'History' })).toHaveAttribute(
            'href',
            '/admin/cms/e5/history',
        );
    });
});

it('makes no empty line of a page that was open too long', () => {
    setAdminPage('/admin/cms/e5', { errors: { expired: '' } });
    renderKit(<CmsEdit {...props} />);

    expect(
        screen.queryByText(w('en', 'admin_cms.edit.errors')),
    ).not.toBeInTheDocument();
});
