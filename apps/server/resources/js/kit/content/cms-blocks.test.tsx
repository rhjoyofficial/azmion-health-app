// CmsBlocks (plan-WP-09 decision 39): the closed block set printed as text nodes. Markup-looking
// text stays text, links keep only the stored href, an image needs its alt text. Both languages,
// Light and Night, axe clean.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { CmsBlocks } from '@/kit/content/cms-blocks';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CmsBlock } from '@/types/admin-pages';

const blocks: CmsBlock[] = [
    { type: 'heading', level: 2, text: 'How a video consult works' },
    {
        type: 'paragraph',
        spans: [
            { text: 'Book a doctor, ' },
            { text: 'pay once', marks: ['bold'] },
            { text: ' and ' },
            { text: 'read the prices', href: '/prices' },
        ],
    },
    {
        type: 'list',
        ordered: true,
        items: [[{ text: 'Pick a time' }], [{ text: 'Join the call' }]],
    },
    {
        type: 'faq',
        question: 'Is it private?',
        answer: [{ text: 'Only your doctor sees your notes.' }],
    },
    {
        type: 'callout',
        tone: 'warning',
        spans: [{ text: 'In danger, call 999.' }],
    },
    {
        type: 'image',
        fileId: 'f1',
        url: '/media/f1',
        alt: 'A doctor on a phone call',
        caption: 'Video consult',
    },
    { type: 'button', label: 'Book now', href: '/app' },
    { type: 'divider' },
];

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'cms blocks, %s',
    (_name, look) => {
        it('renders every block kind with no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<CmsBlocks blocks={blocks} />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', {
                    level: 2,
                    name: 'How a video consult works',
                }),
            ).toBeInTheDocument();
            expect(screen.getByText('pay once').tagName).toBe('STRONG');
            expect(
                screen.getByRole('link', { name: 'read the prices' }),
            ).toHaveAttribute('href', '/prices');
            expect(screen.getAllByRole('listitem')).toHaveLength(2);
            expect(screen.getByText('Is it private?')).toBeInTheDocument();
            expect(
                screen.getByRole('img', { name: 'A doctor on a phone call' }),
            ).toHaveAttribute('src', '/media/f1');
            expect(
                screen.getByRole('link', { name: 'Book now' }),
            ).toHaveAttribute('href', '/app');
            expect(container.querySelector('hr')).not.toBeNull();
            await expectNoAxeViolations(container);
        });
    },
);

describe('cms blocks', () => {
    it('prints markup-looking text as literal text', () => {
        const { container } = renderKit(
            <CmsBlocks
                blocks={[
                    {
                        type: 'paragraph',
                        spans: [{ text: '<script>alert(1)</script><b>x</b>' }],
                    },
                    {
                        type: 'heading',
                        level: 3,
                        text: '<img src=x onerror=y>',
                    },
                ]}
            />,
        );

        expect(
            screen.getByText('<script>alert(1)</script><b>x</b>'),
        ).toBeInTheDocument();
        expect(screen.getByText('<img src=x onerror=y>')).toBeInTheDocument();
        expect(container.querySelector('script')).toBeNull();
        expect(container.querySelector('b')).toBeNull();
        expect(container.querySelector('img')).toBeNull();
    });

    it('an empty list of blocks shows nothing', () => {
        const { container } = renderKit(<CmsBlocks blocks={[]} />);

        expect(container.textContent).toBe('');
    });
});
