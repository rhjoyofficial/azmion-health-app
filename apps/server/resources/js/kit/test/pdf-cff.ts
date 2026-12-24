// A very small font of the kind that newer PDFs carry (CFF), written by hand for the tests of the PDF engine: one letter, A,
// whose drawing the test gives byte by byte, also a damaged one. Entries: header, name, table of contents, strings, shared
// parts (none), then what the table of contents points at.

/** One number of a drawing or of a table, in the form of three bytes. */
export const n = (value: number) => [28, (value >> 8) & 255, value & 255];
const long = (value: number) => [
    29,
    (value >> 24) & 255,
    (value >> 16) & 255,
    (value >> 8) & 255,
    value & 255,
];

/** Orders of a letter. */
export const MOVE = 21;
export const ACROSS = 6;
export const UP = 7;
export const LINE = 5;
export const CALL_OWN_PART = 10;
export const CALL_SHARED_PART = 29;
export const END = 14;

/** A square. */
export const SQUARE = [
    ...n(100),
    ...n(0),
    MOVE,
    ...n(600),
    ACROSS,
    ...n(600),
    UP,
    ...n(-600),
    ACROSS,
    END,
];

function list(items: number[][]): number[] {
    if (items.length === 0) {
        return [0, 0];
    }

    const ends = items.reduce<number[]>(
        (all, item) => [...all, all.at(-1)! + item.length],
        [1],
    );

    return [
        0,
        items.length,
        2,
        ...ends.flatMap((end) => [end >> 8, end & 255]),
        ...items.flat(),
    ];
}

const bytesOf = (text: string) =>
    Array.from(text, (sign) => sign.charCodeAt(0));

/** `part`: for a font in parts, the number of the part that the letter A says it belongs to. There is one part, 0. */
export function cffFont(letter: number[], part?: number): string {
    const isInParts = part !== undefined;
    const letters = list([[END], letter]);
    // The letter A has the number 34 in the table of names of every CFF font.
    const names = [0, 0, isInParts ? 1 : 34];
    const own = [...n(0), 20];
    const strings = list(
        isInParts ? [bytesOf('Adobe'), bytesOf('Identity')] : [],
    );

    const write = (
        at: Record<'names' | 'letters' | 'own' | 'parts' | 'partOf', number>,
    ) => {
        const contents = [
            ...(isInParts ? [...n(391), ...n(392), ...n(0), 12, 30] : []),
            ...long(at.names),
            15,
            ...long(at.letters),
            17,
            ...(isInParts
                ? [...long(at.parts), 12, 36, ...long(at.partOf), 12, 37]
                : [...long(own.length), ...long(at.own), 18]),
        ];
        const start = [
            1,
            0,
            4,
            4,
            ...list([bytesOf('Rep')]),
            ...list([contents]),
            ...strings,
            ...list([]),
        ];
        const pieces = {
            names,
            letters,
            own,
            parts: isInParts
                ? list([[...long(own.length), ...long(at.own), 18]])
                : [],
            partOf: isInParts ? [0, 0, part] : [],
        };
        const found = { ...at };
        let end = start.length;

        for (const key of Object.keys(pieces) as (keyof typeof pieces)[]) {
            found[key] = end;
            end += pieces[key].length;
        }

        return { found, bytes: [...start, ...Object.values(pieces).flat()] };
    };

    // The places do not change the length of the table that names them, so the second writing is right.
    const { found } = write({
        names: 0,
        letters: 0,
        own: 0,
        parts: 0,
        partOf: 0,
    });

    return String.fromCharCode(...write(found).bytes);
}
