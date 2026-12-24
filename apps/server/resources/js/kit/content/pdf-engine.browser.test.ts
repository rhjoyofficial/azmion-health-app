// What a caller may ask of the engine beside the way of the viewer: a page of a fixed size, and only letters that are
// certain (plan-WP-18 decision 7). A health record with wrong letters is worse than no record. Real pdf.js, real browser.
import { describe, expect, it } from 'vite-plus/test';
import bangla from '@/kit/test/fixtures/pdf/bangla.pdf?url';
import { BLACK_BOX, buildPdf, streamObject } from '@/kit/test/pdf-bytes';
import { openPdf } from './pdf-engine';

const signal = new AbortController().signal;

/** A font as Word and the lab programs write it. `file` is its entry for the letters, when it brings any. */
const plainFont = (name: string, flags = 32, file = '') => [
    `<< /Type /Font /Subtype /TrueType /BaseFont /${name} /Encoding /WinAnsiEncoding /FirstChar 32 /LastChar 255 /Widths [${Array(224).fill(500).join(' ')}] /FontDescriptor 11 0 R >>`,
    `<< /Type /FontDescriptor /FontName /${name} /Flags ${flags} /FontBBox [0 0 1000 1000] /ItalicAngle 0 /Ascent 900 /Descent -200 /CapHeight 700 /StemV 80 ${file} >>`,
];

/** A font whose letters are asked by number; the table says which letter a number is. */
const numberedFont = (name: string, table = '') => [
    `<< /Type /Font /Subtype /Type0 /BaseFont /${name} /Encoding /Identity-H /DescendantFonts [12 0 R] /ToUnicode 13 0 R >>`,
    `<< /Type /FontDescriptor /FontName /${name} /Flags 4 /FontBBox [0 0 1000 1000] /ItalicAngle 0 /Ascent 900 /Descent -200 /CapHeight 700 /StemV 80 >>`,
    `<< /Type /Font /Subtype /CIDFontType2 /BaseFont /${name} /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /DW 600 /CIDToGIDMap /Identity /FontDescriptor 11 0 R >>`,
    streamObject(
        `/CIDInit /ProcSet findresource begin 12 dict begin begincmap /CMapName /X def /CMapType 2 def 1 begincodespacerange <0000> <FFFF> endcodespacerange 1 beginbfchar ${table} endbfchar endcmap end end`,
    ),
];
/** Number 1700 is the Bangla letter ka. */
const KA = '<06A4> <0995>';

const text = (show: string, before = '') =>
    `${BLACK_BOX} BT /N 40 Tf ${before} 100 400 Td ${show} Tj ET`;

function open(content: string, objects: string[], onlyCertainLetters?: true) {
    return openPdf(
        buildPdf({
            pages: [BLACK_BOX, content],
            resources: '/Font << /N 10 0 R >>',
            objects,
        }),
        { maxPages: 5, signal, onlyCertainLetters },
    );
}

const UNCERTAIN: [string, string, string[]][] = [
    [
        // The old Bangla fonts keep Bangla shapes in the places of Latin letters: without the font it reads "wng".
        'old Bangla letters of a font that is not in the file',
        text('(wng 11.2)'),
        plainFont('SutonnyMJ'),
    ],
    [
        'Bangla letters of a font that is not in the file',
        text('<06A4>'),
        numberedFont('SolaimanLipi', KA),
    ],
    [
        'a tick of a font that is not in the file: it would read as another letter',
        text('(\\374)'),
        plainFont('Wingdings', 4),
    ],
    [
        'a letter that the font every reader has does not hold: it would be an empty place',
        text('<06A4>'),
        numberedFont('ArialUnicodeMS', KA),
    ],
    [
        'a font that is broken: its words would be an empty place',
        text('(Hb 11.2)'),
        plainFont('SutonnyMJ', 32, '/FontFile2 11 0 R'),
    ],
    [
        'letters shown again after hidden ones',
        `q BT 3 Tr /N 40 Tf 100 400 Td (Hb) Tj ET Q ${text('(Hb)')}`,
        plainFont('SutonnyMJ'),
    ],
];

describe('only certain letters', () => {
    it.each(UNCERTAIN)('refuses %s', async (_, content, objects) => {
        const pdf = await open(content, objects, true);

        await expect(
            pdf.draw(2, { longSide: 800, signal }),
        ).rejects.toMatchObject({ reason: 'letters' });
        // Its own page alone.
        expect((await pdf.draw(1, { longSide: 800, signal })).share).toBe(1);
        // And it stays so when the page is asked for again.
        await expect(
            pdf.draw(2, { longSide: 800, signal }),
        ).rejects.toMatchObject({ reason: 'letters' });
        pdf.close();
    });

    it.each(UNCERTAIN)(
        'is asked for: without it the viewer draws %s as before',
        async (_, content, objects) => {
            const pdf = await open(content, objects);

            expect(
                (await pdf.draw(2, { longSide: 800, signal })).canvas.height,
            ).toBe(800);
            pdf.close();
        },
    );

    it.each([
        ['Arial, which every reader brings', text('(Hb 11.2)'), 'ArialMT'],
        ['Times', text('(Hb 11.2)'), 'TimesNewRomanPSMT'],
        [
            'the hidden words under a scan, whatever their font',
            text('(Hb 11.2)', '3 Tr'),
            'SutonnyMJ',
        ],
        [
            'spaces of a font that is not in the file',
            text('(   )'),
            'SutonnyMJ',
        ],
    ])('draws %s', async (_, content, name) => {
        const pdf = await open(content, plainFont(name), true);

        expect(
            (await pdf.draw(2, { longSide: 800, signal })).canvas.height,
        ).toBe(800);
        pdf.close();
    });

    it('draws Bangla letters that the file carries', async () => {
        const bytes = new Uint8Array(await (await fetch(bangla)).arrayBuffer());
        const pdf = await openPdf(bytes, {
            maxPages: 5,
            signal,
            onlyCertainLetters: true,
        });

        expect(
            (await pdf.draw(1, { longSide: 800, signal })).canvas.width,
        ).toBeGreaterThan(100);
        pdf.close();
    });
});

describe('a page of a fixed size', () => {
    it.each([
        ['[0 0 600 800]', 1500, 2000],
        ['[0 0 800 600]', 2000, 1500],
        ['[0 0 14400 14400]', 2000, 2000],
        ['[0 0 30 40]', 1500, 2000],
    ])('%s ends at %i x %i', async (mediaBox, width, height) => {
        const pdf = await openPdf(buildPdf({ mediaBox }), {
            maxPages: 5,
            signal,
        });
        const { canvas } = await pdf.draw(1, { longSide: 2000, signal });
        pdf.close();

        expect([canvas.width, canvas.height]).toEqual([width, height]);
    });

    it('is never larger than a small phone can hold', async () => {
        const pdf = await openPdf(buildPdf(), { maxPages: 5, signal });
        const { canvas } = await pdf.draw(1, { longSide: 60_000, signal });
        pdf.close();

        expect(canvas.width * canvas.height).toBeLessThanOrEqual(16_777_216);
        expect(canvas.height).toBeGreaterThan(2000);
    });
});
