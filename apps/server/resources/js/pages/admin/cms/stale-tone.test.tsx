// WP-09 step 5 follow-up (the owner's round of 21 Dec, D5a carried to the CMS editor): after a stale
// save the CMS editor shows the stale Alert the way the AD-32 settings editor and the AD-38 brand page
// do: danger tone, announced as an alert, with the same words.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { cmsEdit } from '@/kit/test/admin-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import CmsEdit from './edit';

/** The Alert box that holds the stale words (Alert carries its tone in data-tone). */
function staleBox(words: string): HTMLElement {
    const box = screen.getByText(words).closest<HTMLElement>('[data-tone]');

    if (box === null) {
        throw new Error(`No Alert around "${words}"`);
    }

    return box;
}

describe.each(['en', 'bn'] as const)('CMS editor stale Alert, %s', (locale) => {
    it('is danger and announced, like the settings and brand stale Alerts, with the same words', () => {
        const stale = w(locale, 'common.errors.stale_write');

        setAdminPage('/admin/cms/entries/p3', {
            permissions: ['admin.web_pages.edit'],
            errors: { stale_write: stale },
        });
        renderKit(<CmsEdit {...cmsEdit()} />, { locale });
        const box = staleBox(stale);

        expect(box).toHaveAttribute('data-tone', 'danger');
        expect(box).toHaveAttribute('role', 'alert');
    });
});
