// CmsBlockEditor, WP-09 step 4 (brief-S4 items 1 to 3):
// - F-C4: editing a list keeps the spans (bold, italic, link) of every line whose text did not
//   change, also when lines are added above it; a changed line becomes plain and a short note says
//   its formatting was removed.
// - Item 2: a picture taken back (`url` null) shows a placeholder, never a broken picture.
// - F-C2: an upload hands the page the delete link the server sent, and the page may draw its own
//   controls (Delete image) under a picture block.
// Both languages, Light and Night, axe clean.
import { fireEvent, screen, waitFor } from '@testing-library/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { CmsBlockEditor } from '@/kit/content/cms-block-editor';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CmsBlock } from '@/types/admin-pages';

let latest: CmsBlock[] = [];

type ImageBlock = Extract<CmsBlock, { type: 'image' }>;

function Harness({
    start,
    onImageUploaded,
    imageActions,
}: {
    start: CmsBlock[];
    onImageUploaded?: (fileId: string, deleteUrl: string) => void;
    imageActions?: (block: ImageBlock) => ReactNode;
}) {
    const [blocks, setBlocks] = useState(start);

    return (
        <CmsBlockEditor
            blocks={blocks}
            onChange={(next) => {
                latest = next;
                setBlocks(next);
            }}
            uploadUrl="/admin/cms/images"
            onImageUploaded={onImageUploaded}
            imageActions={imageActions}
        />
    );
}

const list: CmsBlock = {
    type: 'list',
    ordered: false,
    items: [
        [{ text: 'Pick a ' }, { text: 'time', marks: ['bold'] }],
        [{ text: 'Join the call', href: '/join' }],
        [{ text: 'Pay once' }],
    ],
};

const gonePicture: CmsBlock = {
    type: 'image',
    fileId: 'f-gone',
    url: null,
    alt: 'A doctor at the clinic',
    caption: null,
};

const words = {
    en: {
        items: 'List items',
        plain: 'Bold, italic and links were removed from the lines you changed.',
        gone: 'This picture was taken back. Remove this block, then save the draft.',
    },
    bn: {
        items: 'তালিকার বিষয়',
        plain: 'আপনি যে লাইনগুলো বদলেছেন, সেগুলোর মোটা অক্ষর, বাঁকা অক্ষর ও লিংক সরানো হয়েছে।',
        gone: 'এই ছবিটি সরিয়ে নেওয়া হয়েছে। ব্লকটি সরিয়ে দিন, তারপর খসড়া সংরক্ষণ করুন।',
    },
} as const;

beforeEach(() => {
    latest = [];
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'cms block editor, step 4, %s',
    (_name, look) => {
        it('notes the removed formatting, shows a picture taken back as words, and has no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <Harness start={[list, gonePicture]} />,
                { locale: look.locale },
            );

            expect(screen.queryByText(words[look.locale].plain)).toBeNull();
            fireEvent.change(screen.getByLabelText(words[look.locale].items), {
                target: {
                    value: 'Pick a time\nJoin the video call\nPay once',
                },
            });

            expect(
                screen.getByText(words[look.locale].plain),
            ).toBeInTheDocument();
            expect(
                screen.getByText(words[look.locale].gone),
            ).toBeInTheDocument();
            expect(container.querySelectorAll('img')).toHaveLength(0);

            await expectNoAxeViolations(container);
        });
    },
);

describe('cms block editor, list spans (F-C4)', () => {
    it('keeps the spans of the lines whose text did not change', () => {
        renderKit(<Harness start={[list]} />);

        fireEvent.change(screen.getByLabelText('List items'), {
            target: { value: 'Pick a time\nJoin the call\nPay once only' },
        });

        expect(latest).toEqual([
            {
                type: 'list',
                ordered: false,
                items: [
                    [{ text: 'Pick a ' }, { text: 'time', marks: ['bold'] }],
                    [{ text: 'Join the call', href: '/join' }],
                    [{ text: 'Pay once only' }],
                ],
            },
        ]);
        expect(
            screen.queryByText(
                'Bold, italic and links were removed from the lines you changed.',
            ),
        ).toBeNull();
    });

    it('keeps the spans of an unchanged line when a line is added above it', () => {
        renderKit(<Harness start={[list]} />);

        fireEvent.change(screen.getByLabelText('List items'), {
            target: {
                value: 'Book a doctor\nPick a time\nJoin the call\nPay once',
            },
        });

        expect(latest[0]).toEqual({
            type: 'list',
            ordered: false,
            items: [
                [{ text: 'Book a doctor' }],
                [{ text: 'Pick a ' }, { text: 'time', marks: ['bold'] }],
                [{ text: 'Join the call', href: '/join' }],
                [{ text: 'Pay once' }],
            ],
        });
    });

    it('makes a changed line plain and says its formatting was removed', () => {
        renderKit(<Harness start={[list]} />);

        fireEvent.change(screen.getByLabelText('List items'), {
            target: { value: 'Pick a good time\nJoin the call\nPay once' },
        });

        expect(latest[0]).toEqual({
            type: 'list',
            ordered: false,
            items: [
                [{ text: 'Pick a good time' }],
                [{ text: 'Join the call', href: '/join' }],
                [{ text: 'Pay once' }],
            ],
        });
        expect(
            screen.getByText(
                'Bold, italic and links were removed from the lines you changed.',
            ),
        ).toBeInTheDocument();
    });
});

describe('cms block editor, pictures (F-C2, item 2)', () => {
    it('shows a picture taken back as words, never as a picture', () => {
        const { container } = renderKit(<Harness start={[gonePicture]} />);

        expect(
            screen.getByText(
                'This picture was taken back. Remove this block, then save the draft.',
            ),
        ).toBeInTheDocument();
        expect(container.querySelector('img')).toBeNull();
    });

    it('hands the page the delete link of an uploaded picture', async () => {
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
        const uploaded = vi.fn();
        const user = userEvent.setup();
        renderKit(<Harness start={[]} onImageUploaded={uploaded} />);

        await user.upload(
            screen.getByLabelText('Picture'),
            new File(['x'], 'clinic.jpg', { type: 'image/jpeg' }),
        );

        await waitFor(() => expect(latest).toHaveLength(1));
        expect(uploaded).toHaveBeenCalledWith('f9', '/admin/cms/images/f9');
        expect(latest[0]).toEqual({
            type: 'image',
            fileId: 'f9',
            url: '/media/f9',
            alt: '',
            caption: null,
        });
    });

    it('draws the page controls under each picture block', () => {
        const live: CmsBlock = {
            type: 'image',
            fileId: 'f1',
            url: '/media/f1',
            alt: 'The waiting room',
            caption: null,
        };
        renderKit(
            <Harness
                start={[live, { type: 'divider' }]}
                imageActions={(block) => (
                    <button type="button">{`Act on ${block.fileId}`}</button>
                )}
            />,
        );

        expect(
            screen.getByRole('button', { name: 'Act on f1' }),
        ).toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: /^Act on/ })).toHaveLength(
            1,
        );
    });
});
