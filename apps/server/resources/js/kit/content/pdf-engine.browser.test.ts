// What a caller may ask of the engine beside the way of the viewer: a page of a fixed size, and only letters that are
// certain (plan-WP-18 decision 7). A health record with wrong letters is worse than no record. Real pdf.js, real browser.
import { describe, expect, it } from 'vite-plus/test';
import bangla from '@/kit/test/fixtures/pdf/bangla.pdf?url';
import { BLACK_BOX, buildPdf, streamObject } from '@/kit/test/pdf-bytes';
import { openPdf } from './pdf-engine';

const signal = new AbortController().signal;

/** A font as Word and the lab programs write it. `file` is its entry for the letters, when it brings any. */
const plainFont = (
    name: string,
    flags = 32,
    file = '',
    encoding = '/WinAnsiEncoding',
) => [
    `<< /Type /Font /Subtype /TrueType /BaseFont /${name} /Encoding ${encoding} /FirstChar 32 /LastChar 255 /Widths [${Array(224).fill(600).join(' ')}] /FontDescriptor 11 0 R >>`,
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
            resources: '/Font << /N 10 0 R >> /Pattern << /P 12 0 R >>',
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
        'a font whose name only begins like a known one',
        text('(Hb 11.2)'),
        plainFont('TahomaBangla'),
    ],
    [
        'a known Latin font with places the file changed',
        text('(Hb 11.2)'),
        plainFont(
            'Tahoma',
            32,
            '',
            '<< /Type /Encoding /BaseEncoding /WinAnsiEncoding /Differences [72 /B] >>',
        ),
    ],
    [
        'a known Latin font that says it holds signs of its own',
        text('(Hb 11.2)'),
        plainFont('Tahoma', 4),
    ],
    [
        'a known Latin font whose letters are asked by number',
        text('<002B>'),
        numberedFont('Tahoma', '<002B> <0048>'),
    ],
    [
        'Bangla by number in ArialUnicodeMS, where our own letters would stand for other ones',
        text('<00C8>'),
        numberedFont('ArialUnicodeMS', '<00C8> <0995>'),
    ],
    [
        'the words of a pattern',
        `${BLACK_BOX} /Pattern cs /P scn 0 0 600 400 re f`,
        [
            ...plainFont('SutonnyMJ'),
            streamObject(
                'BT /N 40 Tf 10 10 Td (Hb) Tj ET',
                '/Type /Pattern /PatternType 1 /PaintType 1 /TilingType 1 /BBox [0 0 300 100] /XStep 300 /YStep 100 /Resources << /Font << /N 10 0 R >> >>',
            ),
        ],
    ],
    [
        'a drawn letter that writes with a font that is not in the file',
        text('(A)'),
        [
            '<< /Type /Font /Subtype /Type3 /FontBBox [0 0 1000 1000] /FontMatrix [0.001 0 0 0.001 0 0] /CharProcs << /a 11 0 R >> /Encoding << /Type /Encoding /Differences [65 /a] >> /FirstChar 65 /LastChar 65 /Widths [1000] /Resources << /Font << /M 12 0 R >> >> >>',
            streamObject('1000 0 d0 BT /M 900 Tf (H) Tj ET'),
            '<< /Type /Font /Subtype /TrueType /BaseFont /SutonnyMJ /Encoding /WinAnsiEncoding >>',
        ],
    ],
    [
        'letters shown again after hidden ones',
        `q BT 3 Tr /N 40 Tf 100 400 Td (Hb) Tj ET Q ${text('(Hb)')}`,
        plainFont('SutonnyMJ'),
    ],
];

/** The names as programs write them: with a comma, a hyphen or without a space. */
const LATIN_FONTS = [
    'Calibri',
    'Calibri,Bold',
    'Cambria-Bold',
    'Georgia-Italic',
    'MicrosoftSansSerif',
    'SegoeUI',
    'Tahoma',
    'Tahoma,BoldItalic',
    'Verdana-Bold',
];

/** One page with one large sign, in a font of this name. */
async function drawSign(sign: string, name: string): Promise<ImageData> {
    const pdf = await openPdf(
        buildPdf({
            pages: [`BT /N 300 Tf 60 300 Td (${sign}) Tj ET`],
            resources: '/Font << /N 10 0 R >>',
            objects: plainFont(name),
            mediaBox: '[0 0 300 600]',
        }),
        { maxPages: 1, signal, onlyCertainLetters: true },
    );
    const { canvas } = await pdf.draw(1, { longSide: 600, signal });
    pdf.close();
    // An empty canvas would look black everywhere, so two of them alike.
    expect([canvas.width, canvas.height]).toEqual([300, 600]);

    return canvas.getContext('2d')!.getImageData(0, 0, 300, 600);
}

const isInk = ({ data, width, height }: ImageData, x: number, y: number) =>
    x >= 0 &&
    y >= 0 &&
    x < width &&
    y < height &&
    data[(y * width + x) * 4]! < 128;

function firstInkFromTheLeft(picture: ImageData): number {
    for (let x = 0; x < picture.width; x++) {
        for (let y = 0; y < picture.height; y++) {
            if (isInk(picture, x, y)) {
                return x;
            }
        }
    }

    throw new Error('an empty picture');
}

/**
 * The share of the ink of one picture that has no ink of the other one near it. A lent letter stands in the middle of the
 * width the file gives it, so sideways they are laid upon each other first; never up or down, where a comma is an accent.
 */
function strayInk(one: ImageData, other: ImageData): number {
    const aside = firstInkFromTheLeft(other) - firstInkFromTheLeft(one);
    let ink = 0;
    let stray = 0;

    for (let y = 0; y < one.height; y++) {
        for (let x = 0; x < one.width; x++) {
            if (isInk(one, x, y)) {
                ink++;
                const isNear = [-2, 0, 2].some((dy) =>
                    [-2, 0, 2].some((dx) =>
                        isInk(other, x + aside + dx, y + dy),
                    ),
                );
                stray += isNear ? 0 : 1;
            }
        }
    }

    return stray / ink;
}

describe('the signs a lab value lives on', () => {
    // In the bytes of the usual Latin table (WinAnsi). Its minus is the hyphen or the long dash.
    const SIGNS: [string, string][] = [
        ['the hyphen as a minus', '-'],
        ['the dash as a minus', '\\226'],
        ['the decimal point', '.'],
        ['the comma', ','],
        ['less than', '<'],
        ['more than', '>'],
        ['micro', '\\265'],
        ['plus or minus', '\\261'],
        ['a digit', '7'],
    ];

    // Our build draws Arial from the letters of Liberation; the lent font must give the same shapes.
    it.each(SIGNS)(
        '%s of Tahoma looks as it does in Arial',
        async (_, sign) => {
            const wanted = await drawSign(sign, 'ArialMT');
            const got = await drawSign(sign, 'Tahoma');

            expect(strayInk(wanted, got)).toBeLessThan(0.02);
            expect(strayInk(got, wanted)).toBeLessThan(0.02);
        },
    );

    it('stand on fresh white paper: what was painted before with the font of the computer is gone', async () => {
        const pdf = await openPdf(
            buildPdf({
                pages: [
                    '/G gs 0 g 0 0 100 100 re f BT /N 40 Tf 10 300 Td (7) Tj ET',
                ],
                resources:
                    '/Font << /N 10 0 R >> /ExtGState << /G << /ca 0.5 >> >>',
                objects: plainFont('Tahoma'),
                mediaBox: '[0 0 300 600]',
            }),
            { maxPages: 1, signal },
        );
        const { canvas } = await pdf.draw(1, { longSide: 600, signal });
        pdf.close();
        const at = (x: number, y: number) =>
            canvas.getContext('2d')!.getImageData(x, y, 1, 1).data[0]!;

        // Half black on white is 127. Painted twice upon itself it would be 63.
        expect(Math.abs(at(50, 550) - 127)).toBeLessThan(3);
        expect(at(200, 200)).toBe(255);
    });

    it('would notice another sign', async () => {
        const less = await drawSign('<', 'ArialMT');

        expect(strayInk(less, await drawSign('>', 'Tahoma'))).toBeGreaterThan(
            0.2,
        );
        expect(strayInk(less, await drawSign('-', 'Tahoma'))).toBeGreaterThan(
            0.2,
        );
    });
});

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
        'is asked for: without it the page is drawn and says so (%s)',
        async (_, content, objects) => {
            const pdf = await open(content, objects);

            const drawn = await pdf.draw(2, { longSide: 800, signal });
            expect(drawn.canvas.height).toBe(800);
            expect(drawn.lettersUncertain).toBe(true);
            expect(
                (await pdf.draw(1, { longSide: 800, signal })).lettersUncertain,
            ).toBe(false);
            pdf.close();
        },
    );

    it.each([
        ['Arial, which every reader brings', text('(Hb 11.2)'), 'ArialMT'],
        ['Arial Bold', text('(Hb 11.2)'), 'Arial,Bold'],
        ['Times', text('(Hb 11.2)'), 'TimesNewRomanPSMT'],
        ['Times Bold', text('(Hb 11.2)'), 'TimesNewRomanPS-BoldMT'],
        ...LATIN_FONTS.map((name): [string, string, string] => [
            `${name}, which lab programs often leave out`,
            text('(Hb 11.2)'),
            name,
        ]),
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
