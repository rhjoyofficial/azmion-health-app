// Losses that pdf.js only writes as a warning inside its worker (pdf-reader.ts). Every warning on the list of that file has a
// file here that makes it, so a new version of pdf.js with other words turns this red. Real pdf.js, real browser.
import liberation from '/node_modules/pdfjs-dist/standard_fonts/LiberationSans-Regular.ttf?url';
import { describe, expect, it } from 'vite-plus/test';
import { BLACK_BOX, buildPdf, streamObject } from '@/kit/test/pdf-bytes';
import type { PdfParts } from '@/kit/test/pdf-bytes';
import {
    CALL_OWN_PART,
    CALL_SHARED_PART,
    LINE,
    SQUARE,
    cffFont,
    n,
} from '@/kit/test/pdf-cff';
import { openPdf } from './pdf-engine';

const signal = new AbortController().signal;
const fontEntries = (file: string) =>
    `<< /Type /FontDescriptor /FontName /Rep /Flags 32 /FontBBox [0 0 1000 1000] /ItalicAngle 0 /Ascent 900 /Descent -200 /CapHeight 700 /StemV 80 ${file} >>`;
const words = (show: string) =>
    `${BLACK_BOX} BT /N 40 Tf 10 10 Td ${show} Tj ET`;

/** A page that writes the letter A of this font. */
const withLetter = (letter: number[]): PdfParts => ({
    pages: [words('(A)'), BLACK_BOX],
    resources: '/Font << /N 10 0 R >>',
    objects: [
        '<< /Type /Font /Subtype /Type1 /BaseFont /Rep /Encoding /WinAnsiEncoding /FirstChar 65 /LastChar 65 /Widths [700] /FontDescriptor 11 0 R >>',
        fontEntries('/FontFile3 12 0 R'),
        streamObject(cffFont(letter), '/Subtype /Type1C'),
    ],
});

const withLetterOfPart = (part: number): PdfParts => ({
    pages: [words('<0001>'), BLACK_BOX],
    resources: '/Font << /N 10 0 R >>',
    objects: [
        '<< /Type /Font /Subtype /Type0 /BaseFont /Rep /Encoding /Identity-H /DescendantFonts [13 0 R] >>',
        fontEntries('/FontFile3 12 0 R'),
        streamObject(cffFont(SQUARE, part), '/Subtype /CIDFontType0C'),
        '<< /Type /Font /Subtype /CIDFontType0 /BaseFont /Rep /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /DW 700 /FontDescriptor 11 0 R >>',
    ],
});

async function withTrueType(shapes: 'glyf' | 'gone'): Promise<PdfParts> {
    const bytes = new Uint8Array(await (await fetch(liberation)).arrayBuffer());
    const font = Array.from(bytes, (byte) => String.fromCharCode(byte)).join(
        '',
    );

    return {
        pages: [words('(A)'), BLACK_BOX],
        resources: '/Font << /N 10 0 R >>',
        objects: [
            '<< /Type /Font /Subtype /TrueType /BaseFont /Rep /Encoding /WinAnsiEncoding /FirstChar 65 /LastChar 65 /Widths [700] /FontDescriptor 11 0 R >>',
            fontEntries('/FontFile2 12 0 R'),
            // The table with the shapes of the letters gets a name nobody looks for.
            streamObject(font.replace('glyf', shapes)),
        ],
    };
}

const withPicture = (sides: string): PdfParts => ({
    pages: [`${BLACK_BOX} q 100 0 0 100 0 0 cm /P Do Q`, BLACK_BOX],
    resources: '/XObject << /P 10 0 R >>',
    objects: [
        streamObject(
            ' '.repeat(400),
            `/Type /XObject /Subtype /Image ${sides} /ColorSpace /DeviceGray /BitsPerComponent 8`,
        ),
    ],
});

const withStamp = (colour: string): PdfParts => ({
    pages: [BLACK_BOX, BLACK_BOX],
    page: '/Annots [10 0 R]',
    objects: [
        `<< /Type /Annot /Subtype /Stamp /Rect [10 10 110 110] /C ${colour} /AP << /N 12 0 R >> >>`,
        '<< /broken [ (',
        streamObject(
            '0 g 0 0 50 50 re f',
            '/Type /XObject /Subtype /Form /BBox [0 0 100 100]',
        ),
    ],
});

const open = async (parts: PdfParts | Promise<PdfParts>) =>
    openPdf(buildPdf(await parts), { maxPages: 5, signal });
const size = { longSide: 400, signal };

describe('a loss that pdf.js only writes as a warning', () => {
    it.each<[string, () => PdfParts | Promise<PdfParts>]>([
        ['a picture without its width', () => withPicture('/Height 20')],
        [
            'a font without the shapes of its letters',
            () => withTrueType('gone'),
        ],
        [
            'a letter with more numbers than a letter may hold',
            () => withLetter([...Array<number>(60).fill(139), ...SQUARE]),
        ],
        [
            'a letter that calls a part its font does not have',
            () => withLetter([...n(1), CALL_OWN_PART, ...SQUARE]),
        ],
        [
            'a letter that calls a shared part its font does not have',
            () => withLetter([...n(1), CALL_SHARED_PART, ...SQUARE]),
        ],
        [
            'a letter with a line that has half its numbers',
            () => withLetter([...n(1), LINE, ...SQUARE]),
        ],
        [
            'a letter that belongs to a part that is not there',
            () => withLetterOfPart(7),
        ],
        ['a stamp that cannot be read', () => withStamp('11 0 R')],
    ])('refuses the document: %s', async (_, parts) => {
        const pdf = await open(parts());

        await expect(pdf.draw(1, size)).rejects.toMatchObject({
            reason: 'broken',
        });
        // The warning names no page, so no page is trusted any more.
        await expect(pdf.draw(2, size)).rejects.toMatchObject({
            reason: 'broken',
        });
        pdf.close();
    });

    it.each<[string, () => PdfParts | Promise<PdfParts>]>([
        ['a picture with its sides', () => withPicture('/Width 20 /Height 20')],
        ['a font with its shapes', () => withTrueType('glyf')],
        ['a sound letter', () => withLetter(SQUARE)],
        ['a sound letter of a font in parts', () => withLetterOfPart(0)],
        ['a stamp', () => withStamp('[1 0 0]')],
        [
            'a warning that is not on the list: an order nobody knows',
            () => ({ pages: [`${BLACK_BOX} 1 Tk`, BLACK_BOX] }),
        ],
    ])('changes nothing else: %s', async (_, parts) => {
        const pdf = await open(parts());

        expect((await pdf.draw(1, size)).canvas.height).toBe(400);
        expect((await pdf.draw(2, size)).canvas.height).toBe(400);
        pdf.close();
    });
});
