// CmsBlockEditor (plan-WP-09 decision 39, 44): add, edit, move and remove blocks of the closed set;
// an image is uploaded to the URL from the props and needs its alt text. Both languages, Light
// and Night, axe clean.
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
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

function Harness({ start }: { start: CmsBlock[] }) {
    const [blocks, setBlocks] = useState(start);

    return (
        <CmsBlockEditor
            blocks={blocks}
            onChange={(next) => {
                latest = next;
                setBlocks(next);
            }}
            uploadUrl="/admin/cms/images"
        />
    );
}

const start: CmsBlock[] = [
    { type: 'heading', level: 2, text: 'About us' },
    { type: 'paragraph', spans: [{ text: 'We are a health service.' }] },
];

beforeEach(() => {
    latest = [];
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'cms block editor, %s',
    (_name, look) => {
        it('has a field per block and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<Harness start={start} />, {
                locale: look.locale,
            });

            expect(screen.getByDisplayValue('About us')).toBeInTheDocument();
            expect(
                screen.getByDisplayValue('We are a health service.'),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('cms block editor', () => {
    it('adds a block of the closed set', async () => {
        const user = userEvent.setup();
        renderKit(<Harness start={start} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'Block to add' }),
            'divider',
        );
        await user.click(screen.getByRole('button', { name: 'Add block' }));

        expect(latest).toHaveLength(3);
        expect(latest[2]).toEqual({ type: 'divider' });
    });

    it('edits, moves and removes a block', async () => {
        const user = userEvent.setup();
        renderKit(<Harness start={start} />);

        const heading = screen.getByDisplayValue('About us');
        await user.clear(heading);
        await user.type(heading, 'Who we are');
        expect(latest[0]).toEqual({
            type: 'heading',
            level: 2,
            text: 'Who we are',
        });

        await user.click(
            screen.getAllByRole('button', { name: 'Move down' })[0]!,
        );
        expect(latest.map((block) => block.type)).toEqual([
            'paragraph',
            'heading',
        ]);

        await user.click(
            screen.getAllByRole('button', { name: 'Remove block' })[0]!,
        );
        expect(latest.map((block) => block.type)).toEqual(['heading']);
    });

    it('uploads a picture to the URL from the props and asks for its alt text', async () => {
        const fetchMock = vi.fn(
            async (_input: RequestInfo | URL, _init?: RequestInit) =>
                new Response(
                    JSON.stringify({ fileId: 'f9', url: '/media/f9' }),
                    { status: 200 },
                ),
        );
        vi.stubGlobal('fetch', fetchMock);
        const user = userEvent.setup();
        renderKit(<Harness start={[]} />);

        await user.upload(
            screen.getByLabelText('Picture'),
            new File(['x'], 'clinic.jpg', { type: 'image/jpeg' }),
        );

        await waitFor(() => expect(latest).toHaveLength(1));
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/admin/cms/images');
        expect(latest[0]).toMatchObject({
            type: 'image',
            fileId: 'f9',
            url: '/media/f9',
            alt: '',
        });
        expect(
            screen.getByText(
                'Describe the picture for people who cannot see it.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'Pictures wider or taller than 4096 px are made smaller. A PNG that uses one colour as see-through loses that when it is made smaller: save it with a real transparent layer, or upload it at 4096 px or less.',
            ),
        ).toBeInTheDocument();
    });

    it('shows the server refusal of a picture', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(
                async () =>
                    new Response(
                        JSON.stringify({
                            errors: {
                                file: ['This picture could not be read.'],
                            },
                        }),
                        { status: 422 },
                    ),
            ),
        );
        const user = userEvent.setup();
        renderKit(<Harness start={[]} />);

        await user.upload(
            screen.getByLabelText('Picture'),
            new File(['x'], 'bad.png', { type: 'image/png' }),
        );

        expect(
            await screen.findByText('This picture could not be read.'),
        ).toBeInTheDocument();
        expect(latest).toHaveLength(0);
    });
});
