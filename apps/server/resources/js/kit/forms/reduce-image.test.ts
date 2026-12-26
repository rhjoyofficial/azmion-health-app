// The two optional arguments of reduceImage (plan-WP-18 decision 10 b): the qualities to try and the
// smallest long edge. The browser that really draws is tested in pages/vault.browser.test.tsx.
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { reduceImage } from './reduce-image';

/** Every try as [long edge, quality]; a try weighs its long edge times ten. */
const tries: [number, number][] = [];
const photo = new Blob(['photo'], { type: 'image/jpeg' });

beforeEach(() => {
    tries.length = 0;
    vi.stubGlobal(
        'createImageBitmap',
        vi.fn(async () => ({ width: 3000, height: 4000, close: vi.fn() })),
    );
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({
        fillRect: vi.fn(),
        drawImage: vi.fn(),
    } as unknown as null);
    vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation(
        function (this: HTMLCanvasElement, done, _type, quality) {
            const edge = Math.max(this.width, this.height);
            tries.push([edge, Number(quality)]);
            done(new Blob(['x'.repeat(edge * 10)]));
        },
    );
});

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('reduceImage', () => {
    it('without them tries three qualities and stops at 900 px, as before', async () => {
        await reduceImage(photo, 1);

        expect(tries.slice(0, 3)).toEqual([
            [2000, 0.82],
            [2000, 0.7],
            [2000, 0.6],
        ]);
        expect(tries.at(-1)).toEqual([900, 0.6]);
    });

    it('shrinks by the edge only when one quality is given, down to the edge given', async () => {
        const smallest = await reduceImage(photo, 1, 2000, [0.85], 1200);

        expect(tries).toEqual([
            [2000, 0.85],
            [1500, 0.85],
            [1200, 0.85],
        ]);
        expect(smallest.size).toBe(12_000);
    });

    it('stops at the first picture that fits', async () => {
        const fits = await reduceImage(photo, 15_000, 2000, [0.85], 900);

        expect(fits.size).toBe(15_000);
        expect(tries).toHaveLength(2);
    });
});
