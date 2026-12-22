// The CMS editor against a lost update (security check of 22 Dec). Every write on this page keeps
// the page (publish, restore, unpublish, a picture taken back, and "Save draft" itself), so the
// typed text lives on while a newer version arrives in the props. The text and the version it is
// based on are ONE snapshot: old text is never saved as if it were based on a version it was not
// typed on. An untouched editor goes on from the newer version, one with typing says that
// someone else saved, keeps the typing and saves nothing until the fresh values are loaded.
// The order on the website and the row version of the entry are such a pair too.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { cmsEdit } from '@/kit/test/admin-fixtures';
import { renderKit } from '@/kit/test/render';
import type { CmsEditPageProps } from '@/types/admin-pages';
import CmsEdit from './edit';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const CHANGED = 'This was changed by someone else after you opened the form.';
const URL = '/admin/cms/entries/p3';

const base = cmsEdit();
/** A service entry, which has an order on the website, at version 2. */
const first: CmsEditPageProps = {
    ...base,
    entry: { ...base.entry, kind: 'service', sort: 3, version: 'W/"p3-1"' },
};

/** The page with version 3, saved by someone else (or made by "Restore"). */
const second: CmsEditPageProps = {
    ...first,
    draft: {
        versionNo: 3,
        title: 'Dengue: the five signs',
        summary: 'Rewritten by the medical lead.',
        blocks: [{ type: 'heading', level: 2, text: 'The five signs' }],
        seo: { title: 'Five signs', description: 'Know them.' },
    },
    versions: [
        {
            ...first.versions[0]!,
            id: 'v3',
            versionNo: 3,
            restoreUrl: `${URL}/restore/v3`,
        },
        ...first.versions,
    ],
};

/** The page after a publish: the entry row moved, the text and the order did not. */
const published: CmsEditPageProps = {
    ...first,
    entry: {
        ...first.entry,
        status: 'published',
        publishedVersionNo: 2,
        version: 'W/"p3-2"',
    },
};

/** The page after someone else set the order. */
const reordered: CmsEditPageProps = {
    ...first,
    entry: { ...first.entry, sort: 7, version: 'W/"p3-2"' },
};

function titleField() {
    return screen.getByRole('textbox', { name: /^Title/ });
}

function orderField() {
    return screen.getByRole('textbox', { name: /^Order on the website/ });
}

async function retype(
    user: ReturnType<typeof userEvent.setup>,
    field: HTMLElement,
    text: string,
) {
    await user.clear(field);
    await user.type(field, text);
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(URL, { permissions: ['admin.web_pages.edit'] });
});

describe('cms editor, a newer version under a kept page', () => {
    it('an untouched editor shows the newer version and saves on it, never the old text', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...first} />);

        rerender(<CmsEdit {...second} />);

        expect(titleField()).toHaveValue('Dengue: the five signs');
        expect(screen.queryByText(CHANGED)).toBeNull();

        await user.click(screen.getByRole('button', { name: 'Save draft' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[1]).toEqual({
            title: 'Dengue: the five signs',
            summary: 'Rewritten by the medical lead.',
            blocks: second.draft.blocks,
            seo: { title: 'Five signs', description: 'Know them.' },
            basedOnVersion: 3,
        });
    });

    it('typing is kept, the page says so, and nothing is saved over the newer version', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...first} />);

        await retype(user, titleField(), 'My title');
        rerender(<CmsEdit {...second} />);

        expect(titleField()).toHaveValue('My title');
        expect(screen.getByText(CHANGED)).toBeInTheDocument();

        const save = screen.getByRole('button', { name: 'Save draft' });
        expect(save).toBeDisabled();
        await user.click(save);

        expect(post).not.toHaveBeenCalled();
    });

    it('a refused stale save does not become a good one on the second press', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...first} />);

        await retype(user, titleField(), 'My title');
        await user.click(screen.getByRole('button', { name: 'Save draft' }));
        expect(post.mock.calls[0]?.[1]).toMatchObject({ basedOnVersion: 2 });

        // The server answered 409; Inertia visited the page again and kept what was typed.
        setAdminPage(URL, {
            permissions: ['admin.web_pages.edit'],
            errors: { stale_write: 'Someone else changed this.' },
        });
        rerender(<CmsEdit {...second} />);
        await user.click(screen.getByRole('button', { name: 'Save draft' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(titleField()).toHaveValue('My title');
    });

    it('the fresh values can be loaded over the typing, and then saved on', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...first} />);

        await retype(user, titleField(), 'My title');
        rerender(<CmsEdit {...second} />);
        await user.click(
            screen.getByRole('button', { name: 'Load the fresh values' }),
        );

        expect(titleField()).toHaveValue('Dengue: the five signs');
        expect(screen.queryByText(CHANGED)).toBeNull();

        await retype(user, titleField(), 'My title');
        await user.click(screen.getByRole('button', { name: 'Save draft' }));

        expect(post.mock.calls[0]?.[1]).toMatchObject({
            title: 'My title',
            summary: 'Rewritten by the medical lead.',
            basedOnVersion: 3,
        });
    });

    it('goes on from what the server stored after its own save', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...first} />);

        await retype(user, titleField(), 'my title');
        await user.click(screen.getByRole('button', { name: 'Save draft' }));

        // The server tidied the title on the way in.
        const stored: CmsEditPageProps = {
            ...first,
            draft: { ...first.draft, versionNo: 3, title: 'My title' },
        };
        const options = post.mock.calls[0]?.[2] as unknown as {
            onSuccess: (page: unknown) => void;
            onFinish: () => void;
        };
        rerender(<CmsEdit {...stored} />);
        act(() => {
            options.onSuccess({ props: stored });
            options.onFinish();
        });

        expect(titleField()).toHaveValue('My title');
        expect(screen.queryByText(CHANGED)).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Save draft' }),
        ).toBeEnabled();
    });

    it('a publish does not hold back what is typed', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...first} />);

        await retype(user, titleField(), 'My title');
        await retype(user, orderField(), '5');
        rerender(<CmsEdit {...published} />);

        expect(screen.queryByText(CHANGED)).toBeNull();
        expect(titleField()).toHaveValue('My title');

        await user.click(screen.getByRole('button', { name: 'Save order' }));

        // The same order stood under the new row version: the typing goes on top of it.
        expect(visit.mock.calls[0]?.[1]).toMatchObject({
            data: { sort: 5, version: 'W/"p3-2"' },
        });
    });
});

describe('cms editor, a newer order under a kept page', () => {
    it('an untouched order shows the newer number and never sends the old one', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...first} />);

        rerender(<CmsEdit {...reordered} />);

        expect(orderField()).toHaveValue('7');

        await user.click(screen.getByRole('button', { name: 'Save order' }));

        expect(visit.mock.calls[0]?.[1]).toMatchObject({
            data: { sort: 7, version: 'W/"p3-2"' },
        });
    });

    it('a typed order is not saved over a newer one', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...first} />);

        await retype(user, orderField(), '5');
        rerender(<CmsEdit {...reordered} />);

        expect(orderField()).toHaveValue('5');
        expect(screen.getByText(CHANGED)).toBeInTheDocument();

        const save = screen.getByRole('button', { name: 'Save order' });
        expect(save).toBeDisabled();
        await user.click(save);

        expect(visit).not.toHaveBeenCalled();
    });
});
