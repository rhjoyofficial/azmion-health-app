// The PDF viewer of plan-WP-11 R13, its states and its rules, with a stand-in for the drawing part
// (pdf-engine.ts). What pdf.js itself does with a hostile file is in pdf-viewer.browser.test.tsx.
import { readFileSync } from 'node:fs';
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { PdfViewer } from './pdf-viewer';
import type { PdfViewerProps } from './pdf-viewer';

const engine = vi.hoisted(() => ({
    openPdf: vi.fn(),
    draw: vi.fn(),
    close: vi.fn(),
}));

vi.mock('./pdf-engine', () => ({ openPdf: engine.openPdf }));

const URL_OF_FILE = '/admin/doctors/credential-files/f1?expires=1&signature=s';
const props: PdfViewerProps = {
    url: URL_OF_FILE,
    label: 'Medical degree',
    maxPages: 10,
};

const fetched = vi.fn<typeof fetch>();

function answer(status = 200, body: BodyInit = '%PDF-1.7', headers = {}) {
    return new Response(status === 204 ? null : body, { status, headers });
}

function bigCanvas(): HTMLCanvasElement {
    const canvas = document.createElement('canvas');
    canvas.width = 800;
    canvas.height = 1000;

    return canvas;
}

beforeEach(() => {
    fetched.mockReset().mockImplementation(() => Promise.resolve(answer()));
    vi.stubGlobal('fetch', fetched);
    engine.close.mockReset();
    engine.draw
        .mockReset()
        .mockImplementation(() =>
            Promise.resolve({ canvas: bigCanvas(), share: 1 }),
        );
    engine.openPdf.mockReset().mockImplementation(() =>
        Promise.resolve({
            pages: 3,
            draw: engine.draw,
            close: engine.close,
        }),
    );
});

const drawnPages = () => engine.draw.mock.calls.map(([page]) => page as number);
const zooms = () =>
    engine.draw.mock.calls.map(
        ([, options]) => (options as { zoom: number }).zoom,
    );
const opened = () => screen.findByRole('img', { name: /Medical degree/ });

describe('opening', () => {
    it('asks the address once, with the sign-in, no cache and no redirect followed, and gives the bytes to the engine', async () => {
        renderKit(<PdfViewer {...props} />);
        await opened();

        expect(fetched).toHaveBeenCalledTimes(1);
        const [url, options] = fetched.mock.calls[0]!;
        expect(url as string).toBe(new URL(URL_OF_FILE, location.href).href);
        expect(options).toMatchObject({
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'manual',
            referrerPolicy: 'no-referrer',
        });
        const [bytes, limits] = engine.openPdf.mock.calls[0]! as [
            Uint8Array,
            { maxPages: number },
        ];
        expect(new TextDecoder().decode(bytes)).toBe('%PDF-1.7');
        expect(limits.maxPages).toBe(10);
    });

    it('says it is opening while it waits', async () => {
        fetched.mockImplementation(() => new Promise(() => undefined));
        renderKit(<PdfViewer {...props} />);

        expect(screen.getByRole('status')).toHaveTextContent(
            'Opening the document',
        );
        await expectNoAxeViolations();
    });

    it.each([
        'https://evil.example/x.pdf',
        '//evil.example/x.pdf',
        'data:application/pdf,x',
        'http://[broken',
    ])('never asks another host (%s)', async (url) => {
        renderKit(<PdfViewer {...props} url={url} />);

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'This document cannot be shown',
        );
        expect(fetched).not.toHaveBeenCalled();
    });

    it('loads the drawing part only when a document is opened', () => {
        const source = readFileSync(
            'resources/js/kit/content/pdf-viewer.tsx',
            'utf8',
        );

        expect(source).toMatch(/import\('\.\/pdf-engine'\)/);
        expect(source).not.toMatch(/^import (?!type )[^;]*pdf-engine/m);
        expect(source).not.toContain('pdfjs-dist');
        // The barrel of the folder must not pull the viewer into every page of the CMS.
        expect(
            readFileSync('resources/js/kit/content/index.ts', 'utf8'),
        ).not.toContain('pdf');
    });
});

describe('what it never offers', () => {
    it('has no link, no frame, no download and no print', async () => {
        const { container } = renderKit(<PdfViewer {...props} />);
        await opened();

        expect(
            container.querySelector('a, iframe, embed, object, [download]'),
        ).toBeNull();
        expect(screen.queryByText(/download|print/i)).toBeNull();
        // The address is a key to the file: it stands nowhere in the page.
        expect(new XMLSerializer().serializeToString(container)).not.toContain(
            'signature',
        );
    });
});

describe('pages', () => {
    it('shows one page at a time and says which', async () => {
        const user = userEvent.setup();
        renderKit(<PdfViewer {...props} />);

        expect(
            await screen.findByRole('img', {
                name: 'Medical degree, page 1 of 3, shown as a picture',
            }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Previous page' }),
        ).toBeDisabled();

        await user.click(screen.getByRole('button', { name: 'Next page' }));
        await screen.findByRole('img', { name: /page 2 of 3/ });
        await user.click(screen.getByRole('button', { name: 'Next page' }));
        await screen.findByRole('img', { name: /page 3 of 3/ });

        expect(drawnPages()).toEqual([1, 2, 3]);
        expect(
            screen.getByRole('button', { name: 'Next page' }),
        ).toBeDisabled();
        expect(document.querySelectorAll('canvas')).toHaveLength(1);
    });

    it('empties the picture of the page before', async () => {
        const user = userEvent.setup();
        const first = bigCanvas();
        engine.draw.mockImplementationOnce(() =>
            Promise.resolve({ canvas: first, share: 1 }),
        );
        renderKit(<PdfViewer {...props} />);
        await opened();
        await waitFor(() => expect(first.isConnected).toBe(true));

        await user.click(screen.getByRole('button', { name: 'Next page' }));
        await screen.findByRole('img', { name: /page 2 of 3/ });

        await waitFor(() => expect(first.isConnected).toBe(false));
        expect([first.width, first.height]).toEqual([0, 0]);
    });

    it('stops a drawing nobody waits for any more', async () => {
        const user = userEvent.setup();
        renderKit(<PdfViewer {...props} />);
        await opened();
        engine.draw.mockImplementation(() => new Promise(() => undefined));

        await user.click(screen.getByRole('button', { name: 'Next page' }));
        await waitFor(() => expect(drawnPages()).toEqual([1, 2]));
        const { signal } = engine.draw.mock.calls[1]![1] as {
            signal: AbortSignal;
        };
        expect(signal.aborted).toBe(false);
        await user.click(screen.getByRole('button', { name: 'Next page' }));

        await waitFor(() => expect(signal.aborted).toBe(true));
    });

    it('a page that cannot be drawn says so, and the other pages stay open', async () => {
        const user = userEvent.setup();
        engine.draw.mockImplementationOnce(() =>
            Promise.reject(new Error('bad picture')),
        );
        renderKit(<PdfViewer {...props} />);

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'Page 1 cannot be shown',
        );
        expect(screen.queryByRole('img', { name: /page 1/ })).toBeNull();

        await user.click(screen.getByRole('button', { name: 'Next page' }));
        await screen.findByRole('img', { name: /page 2 of 3/ });
        expect(screen.queryByRole('alert')).toBeNull();
    });
});

describe('letters that may be wrong', () => {
    const doubtful = () =>
        engine.draw.mockImplementationOnce(() =>
            Promise.resolve({
                canvas: bigCanvas(),
                share: 1,
                lettersUncertain: true,
            }),
        );

    it('shows the page and says so in one line, for this page alone', async () => {
        const user = userEvent.setup();
        doubtful();
        renderKit(<PdfViewer {...props} />);

        expect(
            await screen.findByText(
                'Some letters may look wrong: a font is missing in this file.',
            ),
        ).toBeVisible();
        expect(document.querySelectorAll('canvas')).toHaveLength(1);
        expect(screen.queryByRole('alert')).toBeNull();

        await user.click(screen.getByRole('button', { name: 'Next page' }));
        await screen.findByRole('img', { name: /page 2 of 3/ });
        await waitFor(() =>
            expect(
                screen.queryByText(/Some letters may look wrong/),
            ).toBeNull(),
        );
    });

    it('says it in Bangla too', async () => {
        doubtful();
        renderKit(<PdfViewer {...props} />, { locale: 'bn' });

        expect(
            await screen.findByText(
                'কিছু অক্ষর ভুল দেখাতে পারে: এই ফাইলে একটি ফন্ট নেই।',
            ),
        ).toBeInTheDocument();
    });
});

describe('size and keys', () => {
    it('makes the page larger and smaller in steps, and back to the width', async () => {
        const user = userEvent.setup();
        renderKit(<PdfViewer {...props} />);
        await opened();

        expect(screen.getByText('100%')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Smaller' })).toBeDisabled();
        await user.click(screen.getByRole('button', { name: 'Larger' }));
        await screen.findByText('125%');
        await user.click(screen.getByRole('button', { name: 'Larger' }));
        await screen.findByText('150%');
        await user.click(screen.getByRole('button', { name: 'Fit to width' }));
        await screen.findByText('100%');

        await waitFor(() => expect(zooms()).toEqual([1, 1.25, 1.5, 1]));
    });

    it('listens to the keys on the page alone, and leaves the arrows for scrolling', async () => {
        renderKit(<PdfViewer {...props} />);
        await opened();
        const region = screen.getByRole('region', {
            name: 'Document: Medical degree',
        });
        region.focus();
        expect(region).toHaveFocus();
        expect(region).toHaveAccessibleDescription(/Page Up and Page Down/);

        const press = (key: string, more = {}) =>
            fireEvent.keyDown(region, { key, ...more });

        press('PageDown');
        await screen.findByRole('img', { name: /page 2 of 3/ });
        press('End');
        await screen.findByRole('img', { name: /page 3 of 3/ });
        press('PageUp');
        await screen.findByRole('img', { name: /page 2 of 3/ });
        press('Home');
        await screen.findByRole('img', { name: /page 1 of 3/ });
        press('+');
        await screen.findByText('125%');
        press('-');
        await screen.findByText('100%');

        // fireEvent answers false when the key was taken.
        expect(press('ArrowDown')).toBe(true);
        expect(press('+', { ctrlKey: true })).toBe(true);
        expect(screen.getByText('100%')).toBeInTheDocument();
    });

    it('tells a screen reader the new page', async () => {
        const user = userEvent.setup();
        renderKit(<PdfViewer {...props} />);
        await opened();
        await user.click(screen.getByRole('button', { name: 'Next page' }));

        await waitFor(() =>
            expect(screen.getByRole('status')).toHaveTextContent('Page 2 of 3'),
        );
    });
});

describe('what goes wrong', () => {
    it.each([403, 404, 410])(
        'an address whose time is over (%i) offers a new opening',
        async (status) => {
            const user = userEvent.setup();
            const onRenew = vi.fn();
            fetched.mockImplementation(() => Promise.resolve(answer(status)));
            renderKit(<PdfViewer {...props} onRenew={onRenew} />);

            expect(await screen.findByRole('alert')).toHaveTextContent(
                'The time to open this document is over',
            );
            expect(engine.openPdf).not.toHaveBeenCalled();
            await user.click(
                screen.getByRole('button', { name: 'Open it again' }),
            );
            expect(onRenew).toHaveBeenCalledTimes(1);
            expect(fetched).toHaveBeenCalledTimes(1);
        },
    );

    it('a lost connection can be tried again', async () => {
        const user = userEvent.setup();
        fetched.mockImplementationOnce(() =>
            Promise.reject(new TypeError('Failed to fetch')),
        );
        renderKit(<PdfViewer {...props} />);

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'The document did not arrive',
        );
        await user.click(screen.getByRole('button', { name: 'Try again' }));
        await opened();
        expect(fetched).toHaveBeenCalledTimes(2);
    });

    it('an error of the server is the same', async () => {
        fetched.mockImplementation(() => Promise.resolve(answer(503)));
        renderKit(<PdfViewer {...props} />);

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'The document did not arrive',
        );
    });

    it.each([
        ['locked', 'This document is locked with a password'],
        ['broken', 'This document cannot be shown'],
        ['too_many_pages', 'This document has too many pages'],
    ])('the engine says %s', async (reason, words) => {
        engine.openPdf.mockImplementation(() =>
            Promise.reject(Object.assign(new Error('no'), { reason })),
        );
        renderKit(<PdfViewer {...props} />);

        expect(await screen.findByRole('alert')).toHaveTextContent(words);
        expect(screen.queryByRole('button', { name: 'Next page' })).toBeNull();
        await expectNoAxeViolations();
    });

    it('says the most pages it shows', async () => {
        engine.openPdf.mockImplementation(() =>
            Promise.reject(
                Object.assign(new Error('no'), { reason: 'too_many_pages' }),
            ),
        );
        renderKit(<PdfViewer {...props} maxPages={7} />);

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'at most 7 pages',
        );
    });

    it.each([
        ['the server says so', { 'content-length': '101' }, 'x'],
        ['more arrives than was said', {}, 'x'.repeat(101)],
    ])(
        'a file that is too large is not read to the end: %s',
        async (_, headers, body) => {
            fetched.mockImplementation(() =>
                Promise.resolve(answer(200, body, headers)),
            );
            renderKit(<PdfViewer {...props} maxBytes={100} />);

            expect(await screen.findByRole('alert')).toHaveTextContent(
                'This document is too large to show',
            );
            expect(engine.openPdf).not.toHaveBeenCalled();
        },
    );
});

describe('closing', () => {
    it('frees the file, the picture and the request', async () => {
        const canvas = bigCanvas();
        engine.draw.mockImplementation(() =>
            Promise.resolve({ canvas, share: 1 }),
        );
        const view = renderKit(<PdfViewer {...props} />);
        await opened();
        await waitFor(() => expect(canvas.isConnected).toBe(true));
        const { signal } = fetched.mock.calls[0]![1]!;

        view.unmount();

        await waitFor(() => expect(engine.close).toHaveBeenCalledTimes(1));
        expect(signal?.aborted).toBe(true);
        expect([canvas.width, canvas.height]).toEqual([0, 0]);
    });

    it('closed while the file is still being opened: the engine is closed when it answers', async () => {
        let ready: (value: unknown) => void = () => undefined;
        engine.openPdf.mockImplementation(
            () => new Promise((resolve) => (ready = resolve)),
        );
        const view = renderKit(<PdfViewer {...props} />);
        await waitFor(() => expect(engine.openPdf).toHaveBeenCalled());
        view.unmount();
        await act(async () => {
            ready({ pages: 3, draw: engine.draw, close: engine.close });
            await Promise.resolve();
        });

        await waitFor(() => expect(engine.close).toHaveBeenCalledTimes(1));
        expect(engine.draw).not.toHaveBeenCalled();
    });

    it('another address closes the first document and starts at page 1', async () => {
        const user = userEvent.setup();
        const view = renderKit(<PdfViewer {...props} />);
        await opened();
        await user.click(screen.getByRole('button', { name: 'Next page' }));
        await screen.findByRole('img', { name: /page 2 of 3/ });

        view.rerender(
            <PdfViewer {...props} url="/other?signature=t" label="Card" />,
        );

        await screen.findByRole('img', { name: /Card, page 1 of 3/ });
        expect(engine.close).toHaveBeenCalledTimes(1);
        expect(fetched).toHaveBeenCalledTimes(2);
    });
});

describe('Bangla', () => {
    it('has its words and passes axe', async () => {
        renderKit(<PdfViewer {...props} label="এমবিবিএস সনদ" />, {
            locale: 'bn',
        });

        await screen.findByRole('img', { name: /এমবিবিএস সনদ/ });
        expect(screen.getByRole('button', { name: 'পরের পাতা' })).toBeEnabled();
        await expectNoAxeViolations();
    });
});
