// The CMS editor draws a live picture as a real image (plan-WP-09 step 4 follow-up, review-S4 note). The
// delete-image test checks that no other source is drawn, which also passes when nothing is drawn at all;
// this file pins that the live picture IS drawn, with its link and its alt text, in both languages.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import type { CmsEditPageProps } from '@/types/admin-pages';
import CmsEdit from './edit';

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
        ],
        seo: { title: null, description: null },
    },
    versions: [],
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

beforeEach(() => {
    setAdminPage('/admin/cms/entries/e7', {
        permissions: ['admin.web_pages.edit'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'cms editor, live picture, %s',
    (_name, look) => {
        it('draws the live picture inside main with its link and alt text', () => {
            applyTheme(look.theme);
            renderKit(<CmsEdit {...props} />, { locale: look.locale });

            const images = [
                ...screen.getByRole('main').querySelectorAll('img'),
            ];
            expect(images.length).toBeGreaterThan(0);
            for (const image of images) {
                expect(image.getAttribute('src')).toBe('/media/f1');
                expect(image.getAttribute('alt')).toBe('The waiting room');
            }
        });
    },
);
