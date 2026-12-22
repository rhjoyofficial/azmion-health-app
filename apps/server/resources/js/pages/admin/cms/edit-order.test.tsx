// "Save order" in the editor of a page of the website (review RW8E2, M11): the order is saved on
// its own, so the text typed beside it must live on, whatever the server answers; and the number
// goes on from what the server stored.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    answer,
    keepsPageWhenStale,
    lastWrite,
} from '@/kit/test/accounts-admin';
import { setAdminPage } from '@/kit/test/admin';
import { cmsEdit } from '@/kit/test/admin-fixtures';
import { renderKit } from '@/kit/test/render';
import type { CmsEditPageProps } from '@/types/admin-pages';
import CmsEdit from './edit';

const base = cmsEdit();
const first: CmsEditPageProps = {
    ...base,
    entry: { ...base.entry, kind: 'service', sort: 3, version: 'W/"p3-1"' },
};
const stored: CmsEditPageProps = {
    ...first,
    entry: { ...first.entry, sort: 5, version: 'W/"p3-2"' },
};

const orderBox = () =>
    screen.getByRole('textbox', { name: /^Order on the website/ });
const title = () => screen.getByRole('textbox', { name: /^Title/ });
const saveOrder = () => screen.getByRole('button', { name: 'Save order' });

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/cms/entries/p3', {
        permissions: ['admin.web_pages.edit'],
    });
});

describe('save order', () => {
    it('keeps the page with the text typed in the editor, also after a stale answer', async () => {
        const user = userEvent.setup();
        renderKit(<CmsEdit {...first} />);

        await user.type(title(), ' and more');
        await user.clear(orderBox());
        await user.type(orderBox(), '5');
        await user.click(saveOrder());

        expect(keepsPageWhenStale('visit')).toBe(true);
    });

    it('a number typed while the save was on its way goes on from the stored one', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...first} />);

        await user.clear(orderBox());
        await user.type(orderBox(), '5');
        await user.click(saveOrder());
        await user.type(orderBox(), '7');
        rerender(<CmsEdit {...stored} />);
        answer('visit', { ...stored });

        expect(orderBox()).toHaveValue('57');
        expect(saveOrder()).toBeEnabled();
        await user.click(saveOrder());
        expect(lastWrite('visit').data).toEqual({
            sort: 57,
            version: 'W/"p3-2"',
        });
    });
});
