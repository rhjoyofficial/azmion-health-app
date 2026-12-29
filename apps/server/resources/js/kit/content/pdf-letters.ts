// Which pages of a PDF show only letters that are certain (plan-WP-18 decision 7).
//
// A PDF may name a font and not bring it. pdf.js then lets the browser write the text with whatever font this computer
// has, and a letter may turn into another one: the old Bangla fonts (Bijoy) keep Bangla shapes in the places of Latin
// letters, so "নাম" reads "bvg", and a tick reads "ü". Or the place stays empty, when the font used instead does not hold
// the letter. pdf.js calls all of these pages done.
//
// So this listens to the drawing orders of each page and keeps which fonts its visible letters use. Hidden text does not
// count: many scans carry their words, unseen, under the picture.
import { OPS } from 'pdfjs-dist/legacy/build/pdf.mjs';

export type Orders = { fnArray: number[]; argsArray: unknown[][] };
export type Glyph = {
    unicode: string;
    fontChar: string;
    isInFont: boolean;
    /** The name of its drawing, for a font whose letters are drawings (Type3). */
    operatorListId: unknown;
};
/** What the pen holds: the name pdf.js gave the font, and whether it writes at all. */
export type Pen = { font: unknown; isHidden: boolean };
/** What the worker says about a font (its `fontExtraProperties`). */
type FontFacts = {
    name?: string;
    composite?: boolean;
    isSymbolicFont?: boolean;
    differences?: Map<number, string>;
    defaultEncoding?: string[];
};
/** What a page wrote in one font. */
type Written = { isLatin: boolean; hasEmptyPlace: boolean };
type WrittenByFont = Map<unknown, Written>;

/** Text mode 3 of a PDF: neither filled nor drawn as a line. */
const HIDDEN = 3;
/** Anything a person can see: no space and no control sign. */
export const VISIBLE = /[^\s\p{Cc}\p{Cf}]/u;
/** The Latin letters, digits and signs of the usual encodings, and the minus, the two "or equal" signs and the Greek mu. */
const LATIN =
    /^[\u0020-\u007e\u00a0-\u017f\u0192\u02c6\u02dc\u03bc\u2013\u2014\u2018-\u201a\u201c-\u201e\u2020-\u2022\u2026\u2030\u2039\u203a\u20ac\u2122\u2212\u2264\u2265]$/;

/** The mark of a font of which only the used letters are in the file: such a font is always carried. */
const SUBSET = /^[A-Z]{6}\+/;
const STYLE = /(?:Bold|Italic|Oblique|Regular|MT|PS)+$/;

/** The fonts pdf.js draws with the letters of our build when a file does not bring them. */
const LENT = new Set([
    'Arial',
    'ArialBlack',
    'ArialNarrow',
    'ArialUnicodeMS',
    'Courier',
    'CourierNew',
    'Helvetica',
    'Symbol',
    'Times',
    'TimesNewRoman',
    'TimesRoman',
    'ZapfDingbats',
]);

/** Fonts that lab programs often leave out. In them a Latin letter is always itself, so ours can stand for theirs. */
const LATIN_FONTS = new Set([
    'Calibri',
    'Cambria',
    'Georgia',
    'MicrosoftSansSerif',
    'SegoeUI',
    'Tahoma',
    'Verdana',
]);

/** Orders that lay the pen aside as it is, and orders that take it up again. */
const LAYS_PEN_ASIDE = new Set<number>([
    OPS.save,
    OPS.paintFormXObjectBegin,
    OPS.beginGroup,
    OPS.beginAnnotation,
]);
const TAKES_PEN_UP = new Set<number>([
    OPS.restore,
    OPS.paintFormXObjectEnd,
    OPS.endGroup,
    OPS.endAnnotation,
]);

export const newPens = (): Pen[] => [{ font: null, isHidden: false }];

export const isOrders = (value: unknown): value is Orders =>
    typeof value === 'object' && value !== null && 'fnArray' in value;

/**
 * Every piece of text these orders write, with the pen that writes it, also inside their patterns. `pens` are the pen in
 * use and, before it, those laid aside; the orders of a page come in parts, and it goes on from one part to the next.
 */
export function* textsOf(
    { fnArray, argsArray }: Orders,
    pens: Pen[] = newPens(),
): Generator<{ pen: Pen; glyphs: Glyph[] }> {
    for (const [index, order] of fnArray.entries()) {
        const pen = pens.at(-1)!;
        const args = argsArray[index] ?? [];

        if (LAYS_PEN_ASIDE.has(order)) {
            pens.push({ ...pen });
        } else if (TAKES_PEN_UP.has(order)) {
            if (pens.length > 1) {
                pens.pop();
            }
        } else if (order === OPS.setFont) {
            pen.font = args[0];
        } else if (order === OPS.setGState) {
            for (const [name, value] of args[0] as [string, unknown][]) {
                if (name === 'Font') {
                    pen.font = (value as [string, number])[0];
                }
            }
        } else if (order === OPS.setTextRenderingMode) {
            pen.isHidden = args[0] === HIDDEN;
        } else if (order === OPS.showText) {
            // The numbers between the letters only move the pen.
            const glyphs = (args[0] as (Glyph | number)[]).filter(
                (glyph) => typeof glyph === 'object',
            );
            yield { pen, glyphs };
        } else if (
            order === OPS.setFillColorN ||
            order === OPS.setStrokeColorN
        ) {
            for (const arg of args) {
                if (isOrders(arg)) {
                    yield* textsOf(arg);
                }
            }
        }
    }
}

/** The exact name of the family. Never its beginning: ArialUnicodeMS is not Arial. */
const familyOf = (name: string) =>
    name
        .replace(SUBSET, '')
        .replace(/[\s,_-]/g, '')
        .replace(STYLE, '');

/** One byte is one letter, by a usual Latin table that the file did not change. */
const isPlainLatin = ({
    composite,
    isSymbolicFont,
    differences,
    defaultEncoding,
}: FontFacts) =>
    !composite &&
    !isSymbolicFont &&
    !differences?.size &&
    defaultEncoding?.[65] === 'A';

function write(written: WrittenByFont, orders: Orders, pens?: Pen[]): void {
    for (const { pen, glyphs } of textsOf(orders, pens)) {
        const seen = pen.isHidden
            ? []
            : glyphs.filter(({ unicode }) => VISIBLE.test(unicode));

        if (seen.length > 0) {
            const { isLatin, hasEmptyPlace } = written.get(pen.font) ?? {
                isLatin: true,
                hasEmptyPlace: false,
            };
            written.set(pen.font, {
                isLatin:
                    isLatin &&
                    seen.every(({ fontChar }) => LATIN.test(fontChar)),
                hasEmptyPlace:
                    hasEmptyPlace || seen.some(({ isInFont }) => !isInFont),
            });
        }
    }
}

export function watchLetters(
    port: Worker,
    pageOf: (streamId: unknown) => number | undefined,
) {
    const pages = new Map<number, WrittenByFont>();
    const pensOfStream = new Map<unknown, Pen[]>();
    const facts = new Map<unknown, FontFacts>();
    /** Font => what its own letters write, for a font whose letters are drawings. */
    const insideFont = new Map<unknown, WrittenByFont>();
    let hasLent = false;

    port.addEventListener('message', ({ data }: MessageEvent) => {
        const { action, data: sent, streamId, chunk } = data ?? {};

        if (action === 'commonobj' && sent?.[1] === 'Font') {
            const [font, , { extra, charProcOperatorList }] = sent;
            const inside: WrittenByFont = new Map();
            facts.set(font, extra ?? {});
            insideFont.set(font, inside);

            for (const letter of charProcOperatorList?.values() ?? []) {
                write(inside, letter);
            }
        } else if (
            action === 'FetchBinaryData' &&
            sent?.kind === 'standardFontDataUrl'
        ) {
            hasLent = true;
        }

        const page = isOrders(chunk) ? pageOf(streamId) : undefined;

        if (page !== undefined) {
            const written: WrittenByFont = pages.get(page) ?? new Map();
            const pens = pensOfStream.get(streamId) ?? newPens();
            pages.set(page, written);
            pensOfStream.set(streamId, pens);
            write(written, chunk, pens);
        }
    });

    /** What a page wrote, and what the drawn letters it used write themselves. */
    const allWrittenOn = (page: number): [unknown, Written][] => {
        const written = [...(pages.get(page) ?? [])];
        const opened = new Set<unknown>();

        // The list grows while it is read: a drawn letter may use drawn letters again.
        for (const [font] of written) {
            if (!opened.has(font)) {
                opened.add(font);
                written.push(...(insideFont.get(font) ?? []));
            }
        }

        return written;
    };

    /** Our letters may stand for a font whose letters are asked by number only by chance: the numbers are its own. */
    const isLentByNumber = ({ name = '', composite }: FontFacts) =>
        hasLent &&
        composite === true &&
        !SUBSET.test(name) &&
        LENT.has(familyOf(name));

    /**
     * `isMissing`: pdf.js found no letters for this font, not in the file and not in our build.
     * `toLend` are the missing fonts whose words our own Latin letters can write for certain.
     */
    const judge = (page: number, isMissing: (font: string) => boolean) => {
        const toLend: string[] = [];
        let areCertain = true;

        for (const [font, { isLatin, hasEmptyPlace }] of allWrittenOn(page)) {
            const fact = facts.get(font) ?? {};
            const isGone = isMissing(font as string);

            if (
                isGone &&
                isLatin &&
                isPlainLatin(fact) &&
                LATIN_FONTS.has(familyOf(fact.name ?? ''))
            ) {
                toLend.push(font as string);
            } else if (isGone || hasEmptyPlace || isLentByNumber(fact)) {
                areCertain = false;
            }
        }

        return { areCertain, toLend };
    };

    return { judge };
}
