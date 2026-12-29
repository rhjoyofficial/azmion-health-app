// What is picked becomes pages (plan-WP-18 decisions 7, 8 and 10): the limits of the settings, one
// refusal with its reason, and a PDF that is taken whole or not at all.
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { reduceImage } from '@/kit/forms/reduce-image';
import { vaultPageStates } from '@/kit/test/vault-pages';
import { PdfPagesRefused, pdfPages } from '@/lib/pdf-pages';
import { preparePdf, preparePhoto } from './prepare';

vi.mock('@/kit/forms/reduce-image', () => ({ reduceImage: vi.fn() }));
vi.mock('@/lib/pdf-pages', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/pdf-pages')>()),
    pdfPages: vi.fn(),
}));

const { rules } = vaultPageStates['patient/vault/add'].full.props;
const reduce = vi.mocked(reduceImage);
const draw = vi.mocked(pdfPages);
const weighing = (size: number) => new Blob([new Uint8Array(size)]);
const photo = (type = 'image/jpeg', size = 10) =>
    new File([new Uint8Array(size)], 'x', { type });
const small = weighing(1_000);
let sides = { width: 1414, height: 2000 };
const signal = new AbortController().signal;

beforeEach(() => {
    vi.clearAllMocks();
    reduce.mockResolvedValue(small);
    sides = { width: 1414, height: 2000 };
    vi.stubGlobal(
        'createImageBitmap',
        vi.fn(async () => ({ ...sides, close: vi.fn() })),
    );
});

describe('a photo', () => {
    it('is always drawn anew, also a small one, a tenth under the target', async () => {
        await expect(preparePhoto(photo(), rules)).resolves.toBe(small);
        expect(reduce).toHaveBeenCalledWith(
            expect.any(File),
            460_800,
            2000,
            [0.85],
            900,
        );
    });

    it.each([
        ['type', photo('text/plain'), {}],
        ['too_large', photo('image/jpeg', 21 * 1024 * 1024), { mb: 20 }],
    ])('is refused before it is read: %s', async (reason, file, values) => {
        await expect(preparePhoto(file, rules)).rejects.toMatchObject({
            reason,
            values,
        });
        expect(reduce).not.toHaveBeenCalled();
    });

    it('is refused when this phone cannot open it, when it is a thumbnail, and when it stays too large', async () => {
        reduce.mockRejectedValueOnce(new DOMException('no decoder'));
        await expect(
            preparePhoto(photo('image/heic'), rules),
        ).rejects.toMatchObject({ reason: 'unreadable' });

        sides = { width: 150, height: 400 };
        await expect(preparePhoto(photo(), rules)).rejects.toMatchObject({
            reason: 'too_small',
        });

        sides = { width: 900, height: 900 };
        reduce.mockResolvedValueOnce(weighing(512_001));
        await expect(preparePhoto(photo(), rules)).rejects.toMatchObject({
            reason: 'stays_large',
        });
    });

    it('without a type is judged by the picture itself', async () => {
        await expect(preparePhoto(photo(''), rules)).resolves.toBe(small);
    });
});

describe('a PDF', () => {
    const pages = (...pictures: Blob[]) =>
        draw.mockImplementation(async function* () {
            for (const [index, picture] of pictures.entries()) {
                yield { page: index + 1, pages: pictures.length, picture };
            }
        });

    it('gives its pages in order, with the limits of the settings', async () => {
        const large = weighing(480_000);
        const heard = vi.fn();
        pages(small, large);
        const file = photo('application/pdf');

        await expect(preparePdf(file, rules, signal, heard)).resolves.toEqual([
            small,
            small,
        ]);
        expect(draw).toHaveBeenCalledWith(file, {
            maxPages: 20,
            maxMb: 20,
            signal,
        });
        // The engine made it already: only a page above the target is drawn a second time.
        expect(reduce).toHaveBeenCalledTimes(1);
        expect(reduce.mock.calls[0][0]).toBe(large);
        expect(heard.mock.calls).toEqual([
            [1, 2],
            [2, 2],
        ]);
    });

    it('is refused whole when one page is lost', async () => {
        const refusal = new PdfPagesRefused('page_letters', { page: 2 });
        draw.mockImplementation(async function* () {
            yield { page: 1, pages: 2, picture: small };
            throw refusal;
        });

        await expect(
            preparePdf(photo('application/pdf'), rules, signal, vi.fn()),
        ).rejects.toBe(refusal);
    });

    it('is refused whole when one page stays too large', async () => {
        pages(small, weighing(600_000));
        reduce.mockResolvedValueOnce(weighing(520_000));

        await expect(
            preparePdf(photo('application/pdf'), rules, signal, vi.fn()),
        ).rejects.toMatchObject({ reason: 'page_lost', values: { page: 2 } });
    });
});
