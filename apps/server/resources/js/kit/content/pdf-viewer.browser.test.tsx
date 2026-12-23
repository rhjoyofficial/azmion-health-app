// The PDF viewer with the real pdf.js in the real browser (plan-WP-11 R13): it draws what is on the
// page, and a hostile file draws its page and starts nothing. The page never asks another host.
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { BLACK_BOX, HOSTILE, buildPdf } from '@/kit/test/pdf-bytes';
import type { PdfParts } from '@/kit/test/pdf-bytes';
import bangla from '@/kit/test/fixtures/pdf/bangla.pdf?url';
import closedText from '@/kit/test/fixtures/pdf/hostile-in-closed-text.pdf?url';
import inPicture from '@/kit/test/fixtures/pdf/hostile-objects-in-picture.pdf?url';
import namesTree from '@/kit/test/fixtures/pdf/hostile-names-tree.pdf?url';
import openAction from '@/kit/test/fixtures/pdf/hostile-open-action.pdf?url';
import locked from '@/kit/test/fixtures/pdf/locked.pdf?url';
import jbig2 from '@/kit/test/fixtures/pdf/scan-jbig2.pdf?url';
import jpeg2000 from '@/kit/test/fixtures/pdf/scan-jpeg2000.pdf?url';
import { openPdf } from './pdf-engine';
import { PdfViewer } from './pdf-viewer';

const made: string[] = [];

function address(parts: PdfParts): string {
    const url = URL.createObjectURL(
        new Blob([buildPdf(parts)], { type: 'application/octet-stream' }),
    );
    made.push(url);

    return url;
}

function show(url: string, options: Parameters<typeof renderKitPage>[1] = {}) {
    return renderKitPage(
        <main className="bg-surface-page p-4">
            <h1 className="text-h1 text-text-primary">Document</h1>
            <PdfViewer url={url} label="Medical degree" maxPages={5} />
        </main>,
        options,
    );
}

async function drawn(): Promise<HTMLCanvasElement> {
    await waitFor(
        () => expect(document.querySelector('canvas')).not.toBeNull(),
        { timeout: 20_000 },
    );

    return document.querySelector('canvas')!;
}

/** How dark the middle of a region of the 600 x 800 page is: 0 black, 255 white. */
function light(
    canvas: HTMLCanvasElement,
    [x, y, width, height]: [number, number, number, number],
): number {
    const scale = canvas.width / 600;
    const { data } = canvas
        .getContext('2d')!
        .getImageData(x * scale, y * scale, width * scale, height * scale);
    let sum = 0;

    for (let at = 0; at < data.length; at += 4) {
        sum += data[at]!;
    }

    return sum / (data.length / 4);
}

/** The black box of the fixtures is 100..500 x 100..300 from the top; the rest of the page is white. */
function expectTheBox(canvas: HTMLCanvasElement) {
    expect(light(canvas, [120, 120, 360, 160])).toBeLessThan(5);
    expect(light(canvas, [100, 450, 400, 250])).toBeGreaterThan(250);
}

const started: string[] = [];
const workers: Worker[] = [];
const ended = new Set<Worker>();
const RealWorker = window.Worker;
let fontsBefore = 0;
let addressBefore = '';

beforeEach(() => {
    started.length = 0;
    workers.length = 0;
    ended.clear();
    fontsBefore = document.fonts.size;
    addressBefore = location.href;
    performance.clearResourceTimings();

    window.Worker = class extends RealWorker {
        constructor(url: string | URL, options?: WorkerOptions) {
            super(url, options);
            started.push(`worker ${new URL(url, location.href).origin}`);
            workers.push(this);
        }

        terminate() {
            ended.add(this);
            super.terminate();
        }
    };

    for (const name of [
        'open',
        'alert',
        'confirm',
        'prompt',
        'print',
    ] as const) {
        vi.spyOn(window, name).mockImplementation((() => {
            started.push(name);

            return null;
        }) as never);
    }
});

afterEach(() => {
    window.Worker = RealWorker;
    made.splice(0).forEach((url) => URL.revokeObjectURL(url));
});

function expectNothingStarted() {
    expect(started).toEqual([`worker ${location.origin}`]);
    expect(location.href).toBe(addressBefore);
    expect(
        document.querySelector(
            'a, iframe, embed, object, form, input, video, audio, script[src*="evil"]',
        ),
    ).toBeNull();
    // No font of the file ever reaches the page.
    expect(document.fonts.size).toBe(fontsBefore);

    const hosts = performance
        .getEntriesByType('resource')
        .map((entry) => new URL(entry.name).origin)
        .filter((origin) => origin !== location.origin);
    expect(hosts).toEqual([]);
}

describe('it draws what is on the page', () => {
    it('a plain page, sharp and as wide as its place', async () => {
        await page.viewport(1000, 900);
        await show(address({}));
        const canvas = await drawn();

        expectTheBox(canvas);
        expect(canvas.width).toBeGreaterThanOrEqual(
            Math.floor(canvas.getBoundingClientRect().width),
        );
        expect(
            canvas.getBoundingClientRect().height /
                canvas.getBoundingClientRect().width,
        ).toBeCloseTo(800 / 600, 1);
    });

    it.each([
        ['JBIG2, as office scanners write', jbig2],
        ['JPEG 2000', jpeg2000],
    ])('a scan in %s', async (_, url) => {
        await show(url);
        expectTheBox(await drawn());
        expectNothingStarted();
    });

    it('letters of a font that is not in the file', async () => {
        await show(address({ pages: ['BT /F 200 Tf 100 500 Td (HHH) Tj ET'] }));
        const canvas = await drawn();

        expect(light(canvas, [100, 170, 400, 120])).toBeLessThan(200);
        expect(light(canvas, [100, 450, 400, 250])).toBeGreaterThan(250);
        expectNothingStarted();
    });

    it('Bangla letters of a font in the file', async () => {
        await show(bangla);
        const canvas = await drawn();

        expect(light(canvas, [60, 110, 330, 70])).toBeLessThan(235);
        expect(light(canvas, [60, 450, 480, 250])).toBeGreaterThan(250);
        expectNothingStarted();
    });

    it('what lies over the page too: a filled field is shown, not hidden from the reader', async () => {
        await show(
            address({
                pages: ['1 g 0 0 600 800 re f'],
                catalog: '/AcroForm << /Fields [10 0 R] >>',
                page: '/Annots [10 0 R]',
                objects: [
                    '<< /Type /Annot /Subtype /Widget /FT /Tx /T (n) /F 4 /Rect [100 500 500 700] /AP << /N 11 0 R >> >>',
                    `<< /Type /XObject /Subtype /Form /BBox [0 0 400 200] /Length 21 >>\nstream\n0 g 0 0 400 200 re f \nendstream`,
                ],
            }),
        );

        expectTheBox(await drawn());
        expect(document.querySelector('input')).toBeNull();
    });
});

describe('a hostile file draws its page and starts nothing', () => {
    it.each(Object.entries(HOSTILE))('%s', async (_, parts) => {
        await show(address(parts));
        const canvas = await drawn();
        expectTheBox(canvas);

        // A click and a key where the file put its link or its button.
        const user = userEvent.setup();
        await user.click(canvas);
        await user.keyboard('{Enter}');
        await new Promise((resolve) => setTimeout(resolve, 300));

        expectNothingStarted();
    });

    it.each([
        ['names with a zero byte in the page tree', namesTree],
        ['objects hidden in a picture', inPicture],
        ['a script name ended by byte 0x80', openAction],
        ['objects inside a closed text', closedText],
    ])('a file of the security review: %s', async (_, url) => {
        await show(url);
        // Some of them no reader can open; an error in words is as good as a page.
        await waitFor(
            () =>
                expect(
                    document.querySelector('canvas, [role="alert"]'),
                ).not.toBeNull(),
            { timeout: 20_000 },
        );
        await new Promise((resolve) => setTimeout(resolve, 300));

        expectNothingStarted();
    });
});

describe('limits', () => {
    it('a locked file and a file with too many pages draw nothing', async () => {
        const view = await show(locked);
        expect(
            await screen.findByRole('alert', {}, { timeout: 20_000 }),
        ).toHaveTextContent('locked with a password');
        view.unmount();

        await show(address({ pages: Array(6).fill(BLACK_BOX) as string[] }));
        expect(
            await screen.findByRole('alert', {}, { timeout: 20_000 }),
        ).toHaveTextContent('at most 5 pages');
        expect(document.querySelector('canvas')).toBeNull();
    });

    it('a file that is no PDF is refused in words', async () => {
        const url = URL.createObjectURL(new Blob(['<html>sign in</html>']));
        made.push(url);
        await show(url);

        expect(
            await screen.findByRole('alert', {}, { timeout: 20_000 }),
        ).toHaveTextContent('This document cannot be shown');
    });

    it.each([
        '[0 0 14400 14400]',
        '[0 0 1 14400]',
        '[0 0 14400 1]',
        '[0 0 100000000 100000000]',
    ])(
        'a page of any size stays inside the memory of a small phone (%s)',
        async (mediaBox) => {
            const bytes = buildPdf({ mediaBox });
            const pdf = await openPdf(bytes, {
                maxPages: 5,
                signal: new AbortController().signal,
            });
            const { canvas, share } = await pdf.draw(1, {
                width: 1200,
                zoom: 4,
                ratio: 3,
                signal: new AbortController().signal,
            });
            pdf.close();

            expect(canvas.width * canvas.height).toBeLessThanOrEqual(
                16_777_216,
            );
            expect(Math.max(canvas.width, canvas.height)).toBeLessThanOrEqual(
                8192,
            );
            expect(
                Math.min(canvas.width, canvas.height),
            ).toBeGreaterThanOrEqual(1);
            expect(share).toBeGreaterThan(0);
            expect(share).toBeLessThanOrEqual(1);
        },
    );

    it('a file that takes too long is given up, and its worker ended', async () => {
        await expect(
            openPdf(buildPdf(), {
                maxPages: 5,
                signal: new AbortController().signal,
                timeLimitMs: 0,
            }),
        ).rejects.toMatchObject({ reason: 'broken' });

        expect(workers).toHaveLength(1);
        expect(ended.size).toBe(1);
    });

    it('a picture larger than the limit is an error, never a page with a hole in it', async () => {
        await show(
            address({
                pages: ['q 600 0 0 800 0 0 cm /P Do Q'],
                resources: '/XObject << /P 10 0 R >>',
                objects: [
                    '<< /Type /XObject /Subtype /Image /Width 60000 /Height 60000 /ColorSpace /DeviceGray /BitsPerComponent 1 /Length 1 >>\nstream\nx\nendstream',
                ],
            }),
        );

        expect(
            await screen.findByRole('alert', {}, { timeout: 20_000 }),
        ).toHaveTextContent('Page 1 cannot be shown');
    });
});

describe('closing', () => {
    it('ends the worker and empties the picture', async () => {
        const view = await show(address({}));
        const canvas = await drawn();
        view.unmount();

        await waitFor(() => expect(ended.size).toBe(1));
        expect([canvas.width, canvas.height]).toEqual([0, 0]);
    });
});

describe('the look', () => {
    it.each(combinations)(
        'fits a phone and passes axe with contrast ($theme, $locale)',
        async ({ theme, locale }) => {
            await page.viewport(390, 844);
            await show(address({ pages: [BLACK_BOX, BLACK_BOX] }), {
                theme,
                locale,
                largeText: true,
            });
            await drawn();

            expectFits(390);
            await expectNoAxeViolationsAll();
        },
    );

    it('a larger page scrolls inside its own place', async () => {
        await page.viewport(390, 844);
        await show(address({}));
        const first = await drawn();
        const before = first.width;
        await userEvent.click(screen.getByRole('button', { name: 'Larger' }));
        await waitFor(() =>
            expect(document.querySelector('canvas')!.width).toBeGreaterThan(
                before,
            ),
        );

        expectFits(390);
        const region = screen.getByRole('region', { name: /Medical degree/ });
        expect(region.scrollWidth).toBeGreaterThan(region.clientWidth);
    });
});
