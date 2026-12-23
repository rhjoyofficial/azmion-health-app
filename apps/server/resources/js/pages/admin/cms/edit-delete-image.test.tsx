// The CMS editor, Delete image (WP-09 step 4, brief-S4 F-C2 and item 2): a picture block the
// server sent a delete link for (`imageDeleteUrls`, or the `deleteUrl` of an upload) has "Delete
// image"; it asks for a reason and sends DELETE to that link, never a URL the page builds. A
// refusal (image_in_use) stays in the dialog; a picture taken back shows words, never a broken
// picture. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CmsEditPageProps } from '@/types/admin-pages';
import CmsEdit from './edit';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const props: CmsEditPageProps = {
    entry: {
        id: 'e7',
        kind: 'page',
        slug: 'about-us',
        locale: 'en',
        status: 'draft',
        isLegalDraft: false,
        sort: 0,
        version: 'W/"e7-1"',
        publishedVersionNo: null,
        scheduledVersionNo: null,
        scheduledFor: null,
    },
    sibling: null,
    draft: {
        versionNo: 2,
        title: 'About us',
        summary: null,
        blocks: [
            {
                type: 'image',
                fileId: 'f1',
                url: '/media/f1',
                alt: 'The waiting room',
                caption: null,
            },
            { type: 'paragraph', spans: [{ text: 'We care for you.' }] },
            {
                type: 'image',
                fileId: 'f2',
                url: null,
                alt: 'An old picture',
                caption: null,
            },
        ],
        seo: { title: null, description: null },
    },
    versions: [
        {
            id: 'v2',
            versionNo: 2,
            editedBy: 'Tania Akter',
            createdAt: '2026-12-18T10:00:00+06:00',
            isPublished: false,
            isScheduled: false,
            restoreUrl: '/admin/cms/entries/e7/restore/v2',
        },
    ],
    canPublishAsFinal: false,
    canClearLegalDraft: false,
    imageDeleteUrls: { f1: '/admin/cms/images/f1' },
    topics: null,
    actions: {
        saveVersion: '/admin/cms/entries/e7/versions',
        publish: '/admin/cms/entries/e7/publish',
        unpublish: '/admin/cms/entries/e7/unpublish',
        legalDraft: null,
        order: '/admin/cms/entries/e7/order',
        uploadImage: '/admin/cms/images',
        history: '/admin/cms/entries/e7/history',
        back: '/admin/cms/pages',
    },
};

const words = {
    en: {
        delete: 'Delete image',
        gonePreview: 'This picture was taken back, so it is not shown.',
        goneEdit:
            'This picture was taken back. Remove this block, then save the draft.',
    },
    bn: {
        delete: 'ছবি মুছুন',
        gonePreview: 'এই ছবিটি সরিয়ে নেওয়া হয়েছে, তাই দেখানো হচ্ছে না।',
        goneEdit:
            'এই ছবিটি সরিয়ে নেওয়া হয়েছে। ব্লকটি সরিয়ে দিন, তারপর খসড়া সংরক্ষণ করুন।',
    },
} as const;

const inUse =
    'A live or scheduled version shows this picture. Publish a version without it first.';

beforeEach(() => {
    vi.clearAllMocks();
    visit.mockReset();
    setAdminPage('/admin/cms/entries/e7', {
        permissions: ['admin.web_pages.edit'],
    });
});

afterEach(() => {
    vi.unstubAllGlobals();
});

async function confirmDelete(reason: string) {
    const user = userEvent.setup();
    const dialog = screen.getByRole('alertdialog');
    expect(
        within(dialog).getByRole('heading', { name: 'Delete image' }),
    ).toBeInTheDocument();
    const confirm = within(dialog).getByRole('button', {
        name: 'Delete image',
    });
    expect(confirm).toBeDisabled();
    await user.type(within(dialog).getByRole('textbox'), reason);
    await user.click(confirm);

    return dialog;
}

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'cms editor, delete image, %s',
    (_name, look) => {
        it('offers Delete image for the live picture only, shows the taken-back one as words, and has no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<CmsEdit {...props} />, {
                locale: look.locale,
            });

            expect(
                screen.getAllByRole('button', {
                    name: words[look.locale].delete,
                }),
            ).toHaveLength(1);
            expect(
                screen.getByText(words[look.locale].goneEdit),
            ).toBeInTheDocument();
            expect(
                screen.getByText(words[look.locale].gonePreview),
            ).toBeInTheDocument();
            // The page's pictures: the menu beside <main> draws the brand mark as an img.
            for (const image of screen
                .getByRole('main')
                .querySelectorAll('img')) {
                expect(image.getAttribute('src')).toBe('/media/f1');
            }

            await expectNoAxeViolations(container);
        });
    },
);

describe('cms editor, delete image', () => {
    it('sends DELETE with the reason to the link from the props', async () => {
        const user = userEvent.setup();
        renderKit(<CmsEdit {...props} />);

        await user.click(screen.getByRole('button', { name: 'Delete image' }));
        await confirmDelete('Wrong picture');

        expect(visit).toHaveBeenCalledWith(
            '/admin/cms/images/f1',
            expect.objectContaining({
                method: 'delete',
                data: { reason: 'Wrong picture' },
            }),
        );
    });

    it('shows the picture as taken back once the server took it', async () => {
        visit.mockImplementation((_url, options) => {
            options?.onSuccess?.({ props: { errors: {} } } as never);
            options?.onFinish?.({} as never);
        });
        const user = userEvent.setup();
        renderKit(<CmsEdit {...props} />);

        await user.click(screen.getByRole('button', { name: 'Delete image' }));
        await confirmDelete('Wrong picture');

        await waitFor(() =>
            expect(screen.queryByRole('alertdialog')).toBeNull(),
        );
        expect(
            screen.getAllByText(
                'This picture was taken back. Remove this block, then save the draft.',
            ),
        ).toHaveLength(2);
        expect(
            screen.queryByRole('button', { name: 'Delete image' }),
        ).toBeNull();
        expect(screen.getByRole('main').querySelector('img')).toBeNull();
    });

    it('keeps the dialog open with the words of a refusal (image_in_use)', async () => {
        visit.mockImplementation((_url, options) => {
            options?.onError?.({ file: inUse });
            options?.onFinish?.({} as never);
        });
        const user = userEvent.setup();
        renderKit(<CmsEdit {...props} />);

        await user.click(screen.getByRole('button', { name: 'Delete image' }));
        const dialog = await confirmDelete('Wrong picture');

        expect(within(dialog).getByText(inUse)).toBeInTheDocument();
        expect(screen.getByRole('alertdialog')).toBe(dialog);
    });

    it('offers Delete image for a picture uploaded on the page, with the link of the upload answer', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(
                async (_input: RequestInfo | URL, _init?: RequestInit) =>
                    new Response(
                        JSON.stringify({
                            fileId: 'f9',
                            url: '/media/f9',
                            deleteUrl: '/admin/cms/images/f9',
                        }),
                        { status: 201 },
                    ),
            ),
        );
        const user = userEvent.setup();
        renderKit(<CmsEdit {...props} />);

        await user.upload(
            screen.getByLabelText('Picture'),
            new File(['x'], 'clinic.jpg', { type: 'image/jpeg' }),
        );

        await waitFor(() =>
            expect(
                screen.getAllByRole('button', { name: 'Delete image' }),
            ).toHaveLength(2),
        );
        await user.click(
            screen.getAllByRole('button', { name: 'Delete image' })[1]!,
        );
        await confirmDelete('Not this one');

        expect(visit).toHaveBeenCalledWith(
            '/admin/cms/images/f9',
            expect.objectContaining({
                method: 'delete',
                data: { reason: 'Not this one' },
            }),
        );
    });
});
