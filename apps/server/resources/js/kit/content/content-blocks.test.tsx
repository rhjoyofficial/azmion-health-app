// ContentBlocks on the public website (plan-WP-10 decisions 31, 32 and 40): the small copies of a picture
// in `srcset`, the words in the place of a picture that is not there, and every link checked again
// before it is printed.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { ContentBlocks } from '@/kit/content/content-blocks';
import { safeHref } from '@/kit/content/safe-href';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { SiteBlock, SiteImageBlock } from '@/types/site-pages';

const GONE = 'This picture is no longer available';

const picture: SiteImageBlock = {
    type: 'image',
    url: '/media/p1/960',
    width: 1440,
    height: 960,
    copies: [
        { url: '/media/p1/480', width: 480 },
        { url: '/media/p1/960', width: 960 },
    ],
    alt: 'A mother with her child',
    caption: 'At home',
    missing: null,
};

const show = (blocks: SiteBlock[]) =>
    renderKit(<ContentBlocks blocks={blocks} goneText={GONE} />);

describe('a picture of the website', () => {
    it('offers its copies, and is loaded only when it comes near', () => {
        renderKit(
            <ContentBlocks
                blocks={[picture]}
                goneText={GONE}
                imageSizes="(min-width: 50rem) 50rem, 100vw"
            />,
        );
        const image = screen.getByRole('img', {
            name: 'A mother with her child',
        });

        expect(image).toHaveAttribute('src', '/media/p1/960');
        expect(image).toHaveAttribute(
            'srcset',
            '/media/p1/480 480w, /media/p1/960 960w',
        );
        expect(image).toHaveAttribute(
            'sizes',
            '(min-width: 50rem) 50rem, 100vw',
        );
        expect(image).toHaveAttribute('loading', 'lazy');
        expect(image).toHaveAttribute('decoding', 'async');
    });

    it('keeps its place by its own size, or by a box when the size is not known', () => {
        const { unmount } = show([picture]);
        const image = screen.getByRole('img');

        expect(image).toHaveAttribute('width', '1440');
        expect(image).toHaveAttribute('height', '960');
        expect(image).toHaveClass('h-auto', 'max-w-full');
        unmount();

        show([{ ...picture, width: null, height: null }]);
        expect(screen.getByRole('img')).not.toHaveAttribute('width');
        expect(screen.getByRole('img')).not.toHaveAttribute('height');
        expect(screen.getByRole('img')).toHaveClass('aspect-3/2');
    });

    it('low data: the one small copy, with no larger one to choose', () => {
        show([{ ...picture, url: '/media/p1/480', copies: [] }]);
        const image = screen.getByRole('img');

        expect(image).toHaveAttribute('src', '/media/p1/480');
        expect(image).not.toHaveAttribute('srcset');
        expect(image).not.toHaveAttribute('sizes');
    });

    it('low data without a small copy: what the picture shows, in words', () => {
        const { container } = show([
            { ...picture, url: null, copies: [], missing: 'low_data' },
        ]);

        expect(screen.getByText('A mother with her child')).toBeVisible();
        expect(screen.getByText('At home')).toBeVisible();
        expect(screen.queryByText(GONE)).toBeNull();
        expect(container.querySelector('img')).toBeNull();
    });

    it('taken back: the words of the caller, never those of the admin', () => {
        const { container } = show([
            {
                ...picture,
                url: null,
                copies: [],
                alt: '',
                caption: null,
                missing: 'gone',
            },
        ]);

        expect(screen.getByText(GONE)).toBeVisible();
        expect(container.querySelector('img')).toBeNull();
        expect(container.textContent).toBe(GONE);
    });
});

/** What a link must never be, whoever let it through (SafeHref, plan-WP-09 decision 39). */
const REFUSED = [
    'javascript:alert(1)',
    'JaVaScRiPt:alert(1)',
    ' javascript:alert(1)',
    'java\tscript:alert(1)',
    'data:text/html,<b>x</b>',
    'vbscript:x',
    '//evil.example',
    '/\t/evil.example',
    '/\\evil.example',
    '\\\\evil.example',
    'http://example.com',
    'https://user@example.com',
    'https://localhost',
    'https://',
    'ftp://example.com',
    'tel:12',
    'tel:999;x',
    'mailto:x',
    'blog',
    '#top',
    '',
    `/${'a'.repeat(2048)}`,
];

const GOOD = [
    '/bn/doctors',
    '/bn/blog?topic=child#top',
    'https://example.com',
    'https://www.example.com:8443/a/b?c=d#e',
    'tel:999',
    'tel:+880-1700-000000',
    'mailto:help@example.com',
];

describe('a link is checked again when it is printed', () => {
    it.each(REFUSED)('refuses %j: the words stay, as plain text', (href) => {
        expect(safeHref(href)).toBeNull();
        show([
            { type: 'paragraph', spans: [{ text: 'in a text', href }] },
            {
                type: 'list',
                ordered: false,
                items: [[{ text: 'in a list', href }]],
            },
            {
                type: 'faq',
                question: 'Question?',
                answer: [{ text: 'in an answer', href }],
            },
            {
                type: 'callout',
                tone: 'info',
                spans: [{ text: 'in a note', href }],
            },
            { type: 'button', label: 'on a button', href },
        ]);

        expect(screen.queryAllByRole('link')).toEqual([]);
        for (const words of [
            'in a text',
            'in a list',
            'in an answer',
            'in a note',
            'on a button',
        ]) {
            expect(screen.getByText(words)).toBeVisible();
        }
    });

    it.each(GOOD)('prints %s as it came', (href) => {
        expect(safeHref(href)).toBe(href);
        show([{ type: 'button', label: 'Go', href }]);

        expect(screen.getByRole('link', { name: 'Go' })).toHaveAttribute(
            'href',
            href,
        );
    });
});

describe('the outline of the page', () => {
    const headings: SiteBlock[] = [
        { type: 'heading', level: 2, text: 'Upper' },
        { type: 'heading', level: 3, text: 'Lower' },
    ];

    it('starts at level 2, or at 3 under a heading of the page', () => {
        const { unmount } = show(headings);
        expect(
            screen.getByRole('heading', { level: 2, name: 'Upper' }),
        ).toBeVisible();
        unmount();

        renderKit(
            <ContentBlocks
                blocks={headings}
                goneText={GONE}
                headingLevel={3}
                headingId={(index) => `part-${index}`}
            />,
        );
        expect(
            screen.getByRole('heading', { level: 3, name: 'Upper' }),
        ).toHaveAttribute('id', 'part-0');
        expect(
            screen.getByRole('heading', { level: 4, name: 'Lower' }),
        ).toHaveAttribute('id', 'part-1');
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the reading look, %s',
    (_name, look) => {
        it('has no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <ContentBlocks
                    look="reading"
                    goneText={GONE}
                    blocks={[
                        { type: 'heading', level: 2, text: 'Upper' },
                        { type: 'paragraph', spans: [{ text: 'Text' }] },
                        picture,
                        { ...picture, url: null, copies: [], missing: 'gone' },
                        { type: 'button', label: 'Go', href: '/bn' },
                    ]}
                />,
                { locale: look.locale },
            );

            await expectNoAxeViolations(container);
        });
    },
);
