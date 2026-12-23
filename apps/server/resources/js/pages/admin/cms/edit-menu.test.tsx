// The CMS editor's place in the menu (WP-09 step 5, round 1 finding R1-12): the editor lives at
// /admin/cms/entries/{id}, an address under no menu item, so the menu fell back to Home. A blog
// post marks Blog; every other kind (page, FAQ, legal text, service card) marks Website pages.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import type { CmsEditPageProps } from '@/types/admin-pages';
import CmsEdit from './edit';

function propsFor(kind: CmsEditPageProps['entry']['kind']): CmsEditPageProps {
    return {
        entry: {
            id: 'e7',
            kind,
            slug: 'dengue-signs',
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
            versionNo: 1,
            title: 'Dengue: signs to go to hospital',
            summary: null,
            blocks: [{ type: 'paragraph', spans: [{ text: 'Belly pain.' }] }],
            seo: { title: null, description: null },
        },
        versions: [
            {
                id: 'v1',
                versionNo: 1,
                editedBy: 'Tania Akter',
                createdAt: '2026-12-18T10:00:00+06:00',
                isPublished: false,
                isScheduled: false,
                restoreUrl: '/admin/cms/entries/e7/restore/v1',
            },
        ],
        canPublishAsFinal: false,
        canClearLegalDraft: false,
        imageDeleteUrls: {},
        topics: null,
        actions: {
            saveVersion: '/admin/cms/entries/e7/versions',
            publish: '/admin/cms/entries/e7/publish',
            unpublish: '/admin/cms/entries/e7/unpublish',
            legalDraft: null,
            order: '/admin/cms/entries/e7/order',
            uploadImage: '/admin/cms/images',
            history: '/admin/cms/entries/e7/history',
            back: kind === 'post' ? '/admin/cms/posts' : '/admin/cms/pages',
        },
    };
}

describe.each([
    ['post', 'Blog'],
    ['page', 'Website pages'],
    ['faq', 'Website pages'],
    ['legal', 'Website pages'],
    ['service', 'Website pages'],
] as const)('cms editor menu, a %s entry', (kind, item) => {
    it(`marks ${item} in the menu, not Home`, () => {
        setAdminPage('/admin/cms/entries/e7', {
            permissions: ['foundation.menus.read_own', 'admin.web_pages.edit'],
        });
        renderKit(<CmsEdit {...propsFor(kind)} />);

        expect(screen.getByRole('link', { name: 'Home' })).not.toHaveAttribute(
            'aria-current',
            'page',
        );
        expect(screen.getByRole('link', { name: item })).toHaveAttribute(
            'aria-current',
            'page',
        );
    });
});
