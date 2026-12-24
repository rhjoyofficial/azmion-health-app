// A picture inside a PDF that cannot be read must not leave a white place on a page that looks whole
// (plan-WP-11 R13): a reviewer decides on what is shown. pdf.js by itself draws the rest and says "done".
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it } from 'vite-plus/test';
import { renderKitPage } from '@/kit/test/browser-pages';
import { BLACK_BOX, buildPdf, streamObject } from '@/kit/test/pdf-bytes';
import { PdfViewer } from './pdf-viewer';

const made: string[] = [];

/** A picture that says it is JPEG 2000 and is nothing. */
const DAMAGED =
    '<< /Type /XObject /Subtype /Image /Width 400 /Height 400 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /JPXDecode /Length 9 >>\nstream\nnopicture\nendstream';
const SOUND = streamObject(
    ' '.repeat(400),
    '/Type /XObject /Subtype /Image /Width 20 /Height 20 /ColorSpace /DeviceGray /BitsPerComponent 8',
);
const WITH_SOUND_PICTURE = `${BLACK_BOX} q 100 0 0 100 0 0 cm /S Do Q`;
/** Orders that end in an error: the picture they name is not in the file. */
const BREAKS_OFF = `${BLACK_BOX} /Missing Do`;
const WITH_PICTURE = `${BLACK_BOX} q 600 0 0 200 0 0 cm /P Do Q`;

function show(pages: string[]) {
    const url = URL.createObjectURL(
        new Blob(
            [
                buildPdf({
                    pages,
                    resources: '/XObject << /P 10 0 R /S 11 0 R >>',
                    objects: [DAMAGED, SOUND],
                }),
            ],
            { type: 'application/octet-stream' },
        ),
    );
    made.push(url);

    return renderKitPage(
        <PdfViewer url={url} label="Medical degree" maxPages={5} />,
    );
}

const refused = async (page: number) =>
    expect(
        await screen.findByRole('alert', {}, { timeout: 20_000 }),
    ).toHaveTextContent(`Page ${page} cannot be shown`);

afterEach(() => {
    window.Worker = RealWorker;
    made.splice(0).forEach((url) => URL.revokeObjectURL(url));
});

type Said = {
    action?: string;
    stream?: number;
    streamId?: number;
    data?: unknown[];
};

/** What pdf.js calls the messages of a stream. */
const CANCEL = 1;
const ERROR = 5;

const RealWorker = window.Worker;

/**
 * Stands between the reader and the page, and keeps back what a test names, so a message comes exactly when the test says
 * and not when this computer is fast or slow. What is kept back arrives in its own order.
 */
function holdBack() {
    /** Stream number => the page (from 1) whose drawing orders it brings. */
    const pageOf = new Map<number, number>();
    const cancelled = new Set<number>();
    const seen: Said[] = [];
    let kept: { said: Said; deliver: () => void }[] = [];
    let isKept: (said: Said, page?: number) => boolean = () => false;

    window.Worker = class extends RealWorker {
        override postMessage(message: unknown, transfer?: unknown) {
            const { action, stream, streamId, data } = message as {
                action?: string;
                stream?: number;
                streamId?: number;
                data?: { pageIndex: number };
            };

            if (action === 'GetOperatorList') {
                pageOf.set(streamId!, data!.pageIndex + 1);
            } else if (stream === CANCEL) {
                cancelled.add(pageOf.get(streamId!)!);
            }

            super.postMessage(message, transfer as Transferable[]);
        }

        override addEventListener(
            type: string,
            listener: EventListenerOrEventListenerObject,
            options?: boolean | AddEventListenerOptions,
        ) {
            if (type !== 'message' || typeof listener !== 'function') {
                super.addEventListener(type, listener, options);

                return;
            }

            super.addEventListener(
                type,
                (event) => {
                    const said = (event as MessageEvent).data as Said;
                    const deliver = () => listener.call(this, event);

                    if (isKept(said, pageOf.get(said.streamId ?? 0))) {
                        kept.push({ said, deliver });
                    } else {
                        seen.push(said);
                        deliver();
                    }
                },
                options,
            );
        }
    };

    return {
        keep: (rule: typeof isKept) => {
            isKept = rule;
        },
        /** Lets go of what the rule names, in the order it came. */
        release: (rule: (said: Said) => boolean = () => true) => {
            const now = kept.filter(({ said }) => rule(said));
            kept = kept.filter(({ said }) => !rule(said));
            now.forEach(({ deliver }) => deliver());
        },
        hasSeen: (rule: (said: Said) => boolean) => seen.some(rule),
        hasKept: (rule: (said: Said) => boolean) =>
            kept.some(({ said }) => rule(said)),
        hasEnded: (page: number) => cancelled.has(page),
        ofPage: (page: number) => (said: Said) =>
            pageOf.get(said.streamId ?? 0) === page,
    };
}

const isLoss = ({ action, data }: Said) =>
    action === 'obj' && data?.[2] === 'Image' && !data[3];
const isOrders = ({ stream }: Said) => stream !== undefined;

const until = (rule: () => boolean) =>
    waitFor(() => expect(rule()).toBe(true), { timeout: 20_000 });
/** The page is ready, in the words for a screen reader, and really stands there. */
const drawn = async (page: number, pages: number) => {
    await until(() =>
        screen
            .getAllByRole('status')
            .some((said) => said.textContent === `Page ${page} of ${pages}`),
    );
    expect(document.querySelector('canvas')).not.toBeNull();
    expect(screen.queryByRole('alert')).toBeNull();
};
const press = (name: string) =>
    userEvent.click(screen.getByRole('button', { name }));

describe('a loss and a new draw', () => {
    it('is kept when the size changes after the lost picture and before the end of the orders', async () => {
        const wire = holdBack();
        wire.keep((said, page) => page === 1 && isOrders(said));
        await show([WITH_PICTURE]);
        await until(() => wire.hasSeen(isLoss) && wire.hasKept(isOrders));

        await press('Larger');
        await screen.findByText('125%');
        wire.keep(() => false);
        wire.release();

        await refused(1);
        expect(document.querySelector('canvas')).toBeNull();
    });

    it('marks its own page when the picture is lost while the next page is drawn', async () => {
        const wire = holdBack();
        wire.keep(
            (said, page) => isLoss(said) || (page === 2 && isOrders(said)),
        );
        await show([WITH_PICTURE, WITH_SOUND_PICTURE]);
        await until(() => wire.hasKept(isLoss));

        await press('Next page');
        await until(() => wire.hasKept(wire.ofPage(2)));
        wire.release(isLoss);
        wire.keep(() => false);
        wire.release();
        await drawn(2, 2);

        await press('Previous page');
        await refused(1);
    });

    it('marks its own page when the orders break off while the next page is drawn', async () => {
        const wire = holdBack();
        let hasBroken = false;
        wire.keep((said, page) => {
            hasBroken ||= page === 1 && said.stream === ERROR;

            return (page === 1 && hasBroken) || (page === 2 && isOrders(said));
        });
        await show([BREAKS_OFF, WITH_SOUND_PICTURE]);
        await until(() => wire.hasKept(wire.ofPage(1)));

        await press('Next page');
        await until(() => wire.hasKept(wire.ofPage(2)));
        wire.release(wire.ofPage(1));
        wire.keep(() => false);
        wire.release();
        await drawn(2, 2);

        await press('Previous page');
        await refused(1);
    });

    it('is no loss when a sound page is stopped half way: it draws on the next try', async () => {
        const wire = holdBack();
        wire.keep((said, page) => page === 1 && isOrders(said));
        await show([WITH_SOUND_PICTURE, BLACK_BOX]);
        await until(() => wire.hasKept(wire.ofPage(1)));

        // Drawn again at once, with the orders that were on their way.
        await press('Larger');
        await screen.findByText('125%');
        wire.keep(() => false);
        wire.release();
        await drawn(1, 2);
    });

    it('is no loss when a sound page is left half way and opened again after its orders were called off', async () => {
        const wire = holdBack();
        wire.keep((said, page) => page === 1 && isOrders(said));
        await show([WITH_SOUND_PICTURE, BLACK_BOX]);
        await until(() => wire.hasKept(wire.ofPage(1)));

        await press('Next page');
        await until(() => wire.hasEnded(1));
        wire.keep(() => false);
        wire.release();
        await drawn(2, 2);

        await press('Previous page');
        await drawn(1, 2);
    });
});

describe('a damaged picture', () => {
    it('makes its page an error, at every size, and leaves the other pages alone', async () => {
        const user = userEvent.setup();
        await show([WITH_PICTURE, BLACK_BOX]);
        await refused(1);

        await user.click(screen.getByRole('button', { name: 'Larger' }));
        await screen.findByText('125%');
        await refused(1);

        await user.click(screen.getByRole('button', { name: 'Next page' }));
        await waitFor(
            () => expect(document.querySelector('canvas')).not.toBeNull(),
            { timeout: 20_000 },
        );
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('is still an error on every page that shows it again', async () => {
        const user = userEvent.setup();
        await show([WITH_PICTURE, WITH_PICTURE, WITH_PICTURE, WITH_PICTURE]);

        for (const page of [1, 2, 3, 4]) {
            await refused(page);
            if (page < 4) {
                await user.click(
                    screen.getByRole('button', { name: 'Next page' }),
                );
                await screen.findByText(`Page ${page + 1} of 4`, {
                    selector: 'span',
                });
            }
        }
    });
});

describe('a font that is in the file and cannot be read', () => {
    /** pdf.js leaves its words out, without a word. */
    const BROKEN_FONT = [
        '<< /Type /Font /Subtype /TrueType /BaseFont /Report /Encoding /WinAnsiEncoding /FontDescriptor 11 0 R >>',
        '<< /Type /FontDescriptor /FontName /Report /Flags 32 /FontBBox [0 0 1000 1000] /ItalicAngle 0 /Ascent 900 /Descent -200 /CapHeight 700 /StemV 80 /FontFile2 11 0 R >>',
    ];
    const showText = (pages: string[]) => {
        const url = URL.createObjectURL(
            new Blob(
                [
                    buildPdf({
                        pages,
                        resources:
                            '/Font << /N 10 0 R >> /ExtGState << /G << /Font [10 0 R 40] >> >>',
                        objects: BROKEN_FONT,
                    }),
                ],
                { type: 'application/octet-stream' },
            ),
        );
        made.push(url);

        return renderKitPage(
            <PdfViewer url={url} label="Medical degree" maxPages={5} />,
        );
    };

    it.each([
        [
            'named in the text',
            `${BLACK_BOX} BT /N 40 Tf 100 400 Td (Hb 11.2) Tj ET`,
        ],
        [
            'named by a drawing state',
            `${BLACK_BOX} /G gs BT 100 400 Td (Hb 11.2) Tj ET`,
        ],
    ])(
        'makes every page with its words an error, and no other page (%s)',
        async (_, words) => {
            await showText([words, BLACK_BOX, words]);
            await refused(1);

            await press('Next page');
            await drawn(2, 3);

            await press('Next page');
            await refused(3);
            expect(document.querySelector('canvas')).toBeNull();
        },
    );
});

describe('a loss one level deeper', () => {
    /** A font whose letters are drawing orders. `letters` is name => object number, `codes` begins at A. */
    const drawnFont = (letters: string, codes: string, more = '') =>
        `<< /Type /Font /Subtype /Type3 /FontBBox [0 0 1000 1000] /FontMatrix [0.001 0 0 0.001 0 0] /CharProcs << ${letters} >> /Encoding << /Type /Encoding /Differences [65 ${codes}] >> /FirstChar 65 /LastChar 67 /Widths [1000 1000 1000] /Resources << /Font << /N 11 0 R /F 3 0 R >> >> ${more} >>`;
    const pattern = (content: string) =>
        streamObject(
            content,
            '/Type /Pattern /PatternType 1 /PaintType 1 /TilingType 1 /BBox [0 0 300 100] /XStep 300 /YStep 100 /Resources << /Font << /N 11 0 R /F 3 0 R /T 15 0 R >> >>',
        );
    const stamp = (content: string) =>
        streamObject(
            content,
            '/Type /XObject /Subtype /Form /BBox [0 0 100 100]',
        );
    const say = (font: string, words: string) =>
        `BT /${font} 40 Tf 10 10 Td (${words}) Tj ET`;
    const PAINT = `${BLACK_BOX} /Pattern cs /P scn 0 0 600 400 re f`;
    const BOX = '1000 0 d0 100 0 800 700 re f';
    /** What programs write for a space: a width, a box of nothing, no drawing. */
    const SPACE = '1000 0 0 0 0 0 d1';
    const BREAKS = '1000 0 d0 /Missing Do';
    /** The letter B of the font is a space. */
    const B_IS_SPACE = streamObject(
        '/CIDInit /ProcSet findresource begin 12 dict begin begincmap /CMapName /X def /CMapType 2 def 1 begincodespacerange <00> <FF> endcodespacerange 3 beginbfchar <41> <0048> <42> <0020> <43> <0049> endbfchar endcmap end end',
    );

    const open = ({
        page,
        inPattern = '',
        inStamp,
        box,
        glyphs = [BOX, SPACE],
        secondFont = drawnFont('/g1 13 0 R', '/g1'),
    }: {
        page: string;
        inPattern?: string;
        inStamp?: string;
        /** Makes the stamp a box to tick, of a form that asks the reader to draw its fields. */
        box?: 'Yes' | 'Off';
        glyphs?: [string, string];
        secondFont?: string;
    }) => {
        const url = URL.createObjectURL(
            new Blob(
                [
                    buildPdf({
                        pages: [page, BLACK_BOX],
                        catalog:
                            '/AcroForm << /Fields [] /NeedAppearances true /DA (/F 12 Tf 0 g) >>',
                        resources:
                            '/Font << /F 3 0 R /T 15 0 R /U 17 0 R >> /Pattern << /P 12 0 R >>',
                        page:
                            inStamp === undefined
                                ? ''
                                : `/Annots [<< /Type /Annot /Rect [10 10 110 110] ${
                                      box === undefined
                                          ? '/Subtype /Stamp /AP << /N 18 0 R >>'
                                          : `/Subtype /Widget /FT /Btn /T (box) /V /${box} /AS /${box} /AP << /N << /Yes 18 0 R >> >>`
                                  } >>]`,
                        objects: [
                            '<< /Type /FontDescriptor /FontName /Report /Flags 32 /FontBBox [0 0 1000 1000] /ItalicAngle 0 /Ascent 900 /Descent -200 /CapHeight 700 /StemV 80 /FontFile2 10 0 R >>',
                            '<< /Type /Font /Subtype /TrueType /BaseFont /Report /Encoding /WinAnsiEncoding /FontDescriptor 10 0 R >>',
                            pattern(inPattern),
                            streamObject(glyphs[0]),
                            streamObject(glyphs[1]),
                            drawnFont(
                                '/g1 13 0 R /g2 14 0 R',
                                '/g1 /g2 /g1',
                                '/ToUnicode 16 0 R',
                            ),
                            B_IS_SPACE,
                            secondFont,
                            stamp(inStamp ?? ''),
                        ],
                    }),
                ],
                { type: 'application/octet-stream' },
            ),
        );
        made.push(url);

        return renderKitPage(
            <PdfViewer url={url} label="Medical degree" maxPages={5} />,
        );
    };

    it.each<[string, Parameters<typeof open>[0]]>([
        [
            'a broken font in a pattern',
            { page: PAINT, inPattern: say('N', 'Hb') },
        ],
        [
            'a broken font in a drawn letter',
            {
                page: `${BLACK_BOX} ${say('T', 'A')}`,
                glyphs: ['1000 0 d0 BT /N 900 Tf (H) Tj ET', SPACE],
            },
        ],
        [
            'a drawn letter that breaks off',
            { page: `${BLACK_BOX} ${say('T', 'A')}`, glyphs: [BREAKS, SPACE] },
        ],
        [
            'a drawn letter that breaks off, in a pattern',
            {
                page: PAINT,
                inPattern: say('T', 'A'),
                glyphs: [BREAKS, SPACE],
            },
        ],
        [
            'a drawn letter that breaks off, after another font was laid aside',
            {
                page: `${BLACK_BOX} BT /T 40 Tf q /F 40 Tf (x) Tj Q 10 10 Td (A) Tj ET`,
                glyphs: [BREAKS, SPACE],
            },
        ],
        [
            'the tick of a box that breaks off',
            { page: BLACK_BOX, box: 'Yes', inStamp: '/Missing Do' },
        ],
        [
            'a stamp that breaks off',
            { page: BLACK_BOX, inStamp: '0 g 0 0 50 50 re f /Missing Do' },
        ],
    ])('makes the page an error: %s', async (_, file) => {
        await open(file);
        await refused(1);
        expect(document.querySelector('canvas')).toBeNull();
    });

    it.each<[string, Parameters<typeof open>[0]]>([
        ['a pattern with words', { page: PAINT, inPattern: say('F', 'Hb') }],
        [
            'drawn letters with a space between them',
            { page: `${BLACK_BOX} ${say('T', 'ABA')}` },
        ],
        [
            'a drawn letter that writes with another font',
            {
                page: `${BLACK_BOX} ${say('T', 'A')}`,
                glyphs: ['1000 0 d0 BT /F 900 Tf (H) Tj ET', SPACE],
            },
        ],
        [
            // g2 is the space of the first font and a letter of the second.
            'two fonts that use one name for a space and for a letter',
            {
                page: `${BLACK_BOX} ${say('T', 'AB')} ${say('U', 'B')}`,
                secondFont: drawnFont('/g1 13 0 R /g2 13 0 R', '/g1 /g2'),
            },
        ],
        ['a stamp', { page: BLACK_BOX, inStamp: '0 g 0 0 50 50 re f' }],
        [
            'a box with its tick',
            { page: BLACK_BOX, box: 'Yes', inStamp: '0 g 0 0 50 50 re f' },
        ],
        [
            'a box without a tick, which has no picture',
            { page: BLACK_BOX, box: 'Off', inStamp: '0 g 0 0 50 50 re f' },
        ],
    ])('leaves a sound page whole: %s', async (_, file) => {
        await open(file);
        await drawn(1, 2);
    });
});
