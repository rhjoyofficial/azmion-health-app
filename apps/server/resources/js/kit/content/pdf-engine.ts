// The drawing part of the PDF viewer (plan-WP-11 R13): the only file that knows pdf.js. It is loaded
// when a document is opened, never with a page (pdf-viewer.tsx imports it on demand).
//
// The bytes come from strangers. What keeps them harmless:
// - pdf.js reads them in a worker of our own build, one worker per document, ended with it. There is no
//   second way: when the worker does not start, nothing is read on the page itself.
// - The page gets pixels alone. There is no annotation layer, so a link, a button or a form is a
//   picture of one; scripts are never asked for and their engine is not in our build.
// - No XFA. Letters are drawn as shapes, so a font of the file never reaches the font reader of the
//   browser, and a document looks the same on every computer.
// - The helper files (fonts that every reader must have, letter tables, picture decoders) are asked by
//   name from the closed list below, from our own build. The file cannot name an address.
// - What cannot be drawn whole is an error, never a page with a hole in it: somebody decides on it.
import {
    AnnotationMode,
    OPS,
    PDFWorker,
    VerbosityLevel,
    getDocument,
} from 'pdfjs-dist/legacy/build/pdf.mjs';
import type { DocumentInitParameters } from 'pdfjs-dist/types/src/display/api';
import PdfReader from 'pdfjs-dist/legacy/build/pdf.worker.min.mjs?worker';

export type PdfProblem = 'locked' | 'too_many_pages' | 'broken';

export class PdfRefused extends Error {
    constructor(readonly reason: PdfProblem) {
        super(reason);
        this.name = 'PdfRefused';
    }
}

export type DrawOptions = {
    /** The place the page may fill at zoom 1, in CSS pixels. */
    width: number;
    zoom: number;
    /** Device pixels per CSS pixel. */
    ratio: number;
    signal: AbortSignal;
};

export type DrawnPage = {
    canvas: HTMLCanvasElement;
    /** How much of the width the page takes at zoom 1: 1, less for a page much taller than wide. */
    share: number;
};

export type OpenedPdf = {
    pages: number;
    draw: (page: number, options: DrawOptions) => Promise<DrawnPage>;
    close: () => void;
};

/** Technical limits, not business values: what a small phone can hold (iOS: 16.7 million pixels). */
const MAX_CANVAS_PIXELS = 16_777_216;
const MAX_CANVAS_SIDE = 8192;
/** An A4 page scanned at 600 dpi is 35 million pixels. */
const MAX_IMAGE_PIXELS = 40_000_000;
const MAX_IMAGE_BYTES_DRAWN = 4 * MAX_CANVAS_PIXELS;
/** A page taller than this many times its width gets narrower instead of longer. */
const MAX_TALL = 4;
const TIME_LIMIT_MS = 30_000;

function byName(files: Record<string, string>): Map<string, string> {
    return new Map(
        Object.entries(files).map(([path, url]) => [
            path.slice(path.lastIndexOf('/') + 1),
            url,
        ]),
    );
}

const helpers = new Map<string, Map<string, string>>([
    [
        'cMapUrl',
        byName(
            import.meta.glob<string>('/node_modules/pdfjs-dist/cmaps/*.bcmap', {
                eager: true,
                exhaustive: true,
                import: 'default',
                query: '?url&no-inline',
            }),
        ),
    ],
    [
        'standardFontDataUrl',
        byName(
            import.meta.glob<string>(
                '/node_modules/pdfjs-dist/standard_fonts/*.{pfb,ttf}',
                {
                    eager: true,
                    exhaustive: true,
                    import: 'default',
                    query: '?url&no-inline',
                },
            ),
        ),
    ],
    [
        'wasmUrl',
        // The two picture decoders. Not the script engine (quickjs) that lies in the same folder.
        byName(
            import.meta.glob<string>(
                '/node_modules/pdfjs-dist/wasm/{jbig2,openjpeg}.wasm',
                {
                    eager: true,
                    exhaustive: true,
                    import: 'default',
                    query: '?url&no-inline',
                },
            ),
        ),
    ],
]);

/** pdf.js asks the page for a helper file; a name that is not on the list gets nothing. */
class OwnHelperFiles {
    async fetch({
        kind,
        filename,
    }: {
        kind: string;
        filename: string;
    }): Promise<Uint8Array> {
        const url = helpers.get(kind)?.get(filename);

        if (url === undefined) {
            throw new Error('not a helper file');
        }

        const response = await fetch(url, { redirect: 'error' });

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        return new Uint8Array(await response.arrayBuffer());
    }
}

/** The kind of a message of pdf.js that ends a stream with an error. */
const STREAM_ERROR = 5;

type Orders = { fnArray: number[]; argsArray: unknown[][] };

/** The fonts that these drawing orders take up, by the names pdf.js gave them. */
function fontsNamedIn({ fnArray, argsArray }: Orders): unknown[] {
    return fnArray.flatMap((order, index) => {
        if (order === OPS.setFont) {
            return [argsArray[index]![0]];
        }
        if (order === OPS.setGState) {
            const changes = argsArray[index]![0] as [string, unknown][];

            return changes
                .filter(([name]) => name === 'Font')
                .map(([, font]) => (font as [string, number])[0]);
        }

        return [];
    });
}

/**
 * Listens to what the worker says beside pdf.js, which goes on when a part of a page is lost: it draws the rest and calls
 * the page done. A lost part is an error in the middle of the drawing orders, a picture sent as nothing, or words in a font
 * that cannot be read: pdf.js leaves their place empty.
 *
 * A loss belongs to its page for as long as the document is open. pdf.js keeps the orders of a drawing that was stopped,
 * so the next drawing of that page may hear of no loss again; and a loss may arrive while another page is drawn. Both
 * messages name their page through the question that pdf.js asked for its orders. One that names no page we asked for
 * is a loss of the whole document.
 */
function watchForHoles(port: Worker) {
    const lostPages = new Set<number>();
    const pageOfStream = new Map<unknown, number>();
    const pageOfProxy = new Map<unknown, number>();
    // A font is sent once, so every page that names it later is held against this list.
    const brokenFonts = new Set<unknown>();
    // Also for a picture that several pages share: it is sent once, so after that no page is trusted.
    let isDocumentLost = false;

    const lose = (page: number | undefined) => {
        if (page === undefined) {
            isDocumentLost = true;
        } else {
            lostPages.add(page);
        }
    };

    const ask = port.postMessage.bind(port) as (
        message: unknown,
        transfer?: Transferable[],
    ) => void;
    port.postMessage = (message: unknown, transfer?: unknown) => {
        const { action, streamId, data } = (message ?? {}) as {
            action?: string;
            streamId?: number;
            data?: { pageIndex: number; pageProxyId: number };
        };

        if (action === 'GetOperatorList' && data) {
            pageOfStream.set(streamId, data.pageIndex + 1);
            pageOfProxy.set(data.pageProxyId, data.pageIndex + 1);
        }

        ask(message, transfer as Transferable[] | undefined);
    };

    port.addEventListener('message', ({ data }: MessageEvent) => {
        const { action, stream, streamId, data: sent, chunk } = data ?? {};

        if (stream === STREAM_ERROR) {
            lose(pageOfStream.get(streamId));
        } else if (action === 'obj' && sent?.[2] === 'Image' && !sent[3]) {
            lose(pageOfProxy.get(sent[1]));
        } else if (
            action === 'commonobj' &&
            sent?.[1] === 'Image' &&
            !sent[2]
        ) {
            isDocumentLost = true;
        } else if (
            action === 'commonobj' &&
            sent?.[1] === 'Font' &&
            sent[2]?.error
        ) {
            brokenFonts.add(sent[0]);
        } else if (
            chunk?.fnArray &&
            fontsNamedIn(chunk).some((font) => brokenFonts.has(font))
        ) {
            lose(pageOfStream.get(streamId));
        }
    });

    return {
        isWhole: (page: number) => !isDocumentLost && !lostPages.has(page),
    };
}

const isLocked = (error: unknown) =>
    error instanceof Error && error.name === 'PasswordException';

function stopped(): DOMException {
    return new DOMException('stopped', 'AbortError');
}

/** The answer of `work`, or a refusal after the time limit, or a stop when nobody waits any more. */
function within<T>(
    work: Promise<T>,
    limitMs: number,
    signal: AbortSignal,
): Promise<T> {
    return new Promise<T>((resolve, reject) => {
        const onStop = () => reject(stopped());
        const timer = setTimeout(
            () => reject(new PdfRefused('broken')),
            limitMs,
        );

        if (signal.aborted) {
            onStop();
        }

        signal.addEventListener('abort', onStop, { once: true });
        work.then(resolve, reject).finally(() => {
            clearTimeout(timer);
            signal.removeEventListener('abort', onStop);
        });
    });
}

export async function openPdf(
    bytes: Uint8Array,
    {
        maxPages,
        signal,
        timeLimitMs = TIME_LIMIT_MS,
    }: { maxPages: number; signal: AbortSignal; timeLimitMs?: number },
): Promise<OpenedPdf> {
    // Our own worker as a port: pdf.js then has no way to fall back to reading on the page itself.
    const port = new PdfReader();
    const holes = watchForHoles(port);
    // The package's own types say that a port is always empty; its code and its documents take a Worker.
    const worker = new PDFWorker({
        port,
        verbosity: VerbosityLevel.ERRORS,
    } as unknown as ConstructorParameters<typeof PDFWorker>[0]);
    const options: DocumentInitParameters = {
        data: bytes,
        worker,
        verbosity: VerbosityLevel.ERRORS,
        BinaryDataFactory: OwnHelperFiles,
        useWorkerFetch: false,
        useSystemFonts: false,
        disableFontFace: true,
        disableWorkerRendering: true,
        enableXfa: false,
        stopAtErrors: true,
        maxImageSize: MAX_IMAGE_PIXELS,
        canvasMaxAreaInBytes: MAX_IMAGE_BYTES_DRAWN,
    };
    const loading = getDocument(options);
    let closed = false;

    const close = () => {
        if (closed) {
            return;
        }

        closed = true;
        // The worker first: a file that keeps it busy for ever must not delay the end.
        port.terminate();
        worker.destroy();
        void loading.destroy().catch(() => undefined);
    };

    const failed = new Promise<never>((_, reject) => {
        port.addEventListener('error', () => reject(new PdfRefused('broken')), {
            once: true,
        });
    });
    failed.catch(() => undefined);

    try {
        const pdf = await within(
            Promise.race([loading.promise, failed]),
            timeLimitMs,
            signal,
        );

        if (pdf.numPages > maxPages) {
            throw new PdfRefused('too_many_pages');
        }

        return {
            pages: pdf.numPages,
            close,
            draw: async (number, { width, zoom, ratio, signal: stop }) => {
                const page = await within(
                    pdf.getPage(number),
                    timeLimitMs,
                    stop,
                );
                const size = page.getViewport({ scale: 1 });

                if (!(size.width > 0 && size.height > 0)) {
                    throw new PdfRefused('broken');
                }

                const share = Math.min(
                    1,
                    (MAX_TALL * size.width) / size.height,
                );
                const wanted = (width * share * zoom * ratio) / size.width;
                const scale = Math.min(
                    wanted,
                    MAX_CANVAS_SIDE / Math.max(size.width, size.height),
                    Math.sqrt(MAX_CANVAS_PIXELS / (size.width * size.height)),
                );
                const viewport = page.getViewport({ scale });
                const canvas = document.createElement('canvas');
                canvas.width = Math.max(1, Math.floor(viewport.width));
                canvas.height = Math.max(1, Math.floor(viewport.height));

                const task = page.render({
                    canvas,
                    viewport,
                    // Drawn as part of the picture, as a printed page shows them: a filled field or a stamp
                    // that the reviewer does not see would be a lie by leaving out.
                    annotationMode: AnnotationMode.ENABLE,
                });

                try {
                    await within(task.promise, timeLimitMs, stop);

                    if (!holes.isWhole(number)) {
                        throw new PdfRefused('broken');
                    }
                } catch (error) {
                    task.cancel();
                    canvas.width = 0;
                    canvas.height = 0;

                    throw error;
                } finally {
                    page.cleanup();
                }

                return { canvas, share };
            },
        };
    } catch (error) {
        close();

        if (error instanceof PdfRefused) {
            throw error;
        }
        if (signal.aborted) {
            throw stopped();
        }

        throw new PdfRefused(isLocked(error) ? 'locked' : 'broken');
    }
}
