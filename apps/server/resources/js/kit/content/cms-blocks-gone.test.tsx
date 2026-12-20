// CmsBlocks, a picture taken back (WP-09 step 4, brief-S4 item 2): the server sends `url` null for
// an image block whose picture was deleted, and the renderer shows a placeholder with words in
// both languages, never a broken picture. Light and Night, axe clean.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { CmsBlocks } from '@/kit/content/cms-blocks';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CmsBlock } from '@/types/admin-pages';

const blocks: CmsBlock[] = [
    { type: 'paragraph', spans: [{ text: 'Before the picture.' }] },
    {
        type: 'image',
        fileId: 'f-gone',
        url: null,
        alt: 'A doctor at the clinic',
        caption: 'Our first clinic',
    },
    {
        type: 'image',
        fileId: 'f-live',
        url: '/media/f-live',
        alt: 'The waiting room',
        caption: null,
    },
];

const gone = {
    en: 'This picture was taken back, so it is not shown.',
    bn: 'এই ছবিটি সরিয়ে নেওয়া হয়েছে, তাই দেখানো হচ্ছে না।',
} as const;

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'cms blocks with a picture taken back, %s',
    (_name, look) => {
        it('shows the placeholder words instead of a picture and has no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<CmsBlocks blocks={blocks} />, {
                locale: look.locale,
            });

            expect(screen.getByText(gone[look.locale])).toBeInTheDocument();
            expect(
                screen.queryByRole('img', { name: 'A doctor at the clinic' }),
            ).toBeNull();
            expect(
                screen.getByRole('img', { name: 'The waiting room' }),
            ).toHaveAttribute('src', '/media/f-live');
            expect(container.querySelectorAll('img')).toHaveLength(1);
            for (const image of container.querySelectorAll('img')) {
                expect(image.getAttribute('src')).not.toBe('');
                expect(image.getAttribute('src')).not.toBeNull();
            }

            await expectNoAxeViolations(container);
        });
    },
);
