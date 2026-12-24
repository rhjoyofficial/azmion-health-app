// The pages of a PDF that a patient picks, as pictures (plan-WP-18 decision 7): every reader of the vault sees pictures, so
// the PDF is drawn here, in the browser of the person, before anything is sent. The pages come one after the other, and
// the next is drawn only when the caller asks for it: a phone never holds two.
//
//   for await (const { page, pages, picture } of pdfPages(file, { maxPages, signal })) { ... }
//
// Leaving the loop, an abort of `signal` and a refusal all end the reader and give its memory back. A refusal refuses the
// whole PDF: a report without its third page looks complete and is not. The person can always take photos instead.
import type { DrawOptions, OpenedPdf } from '@/kit/content/pdf-engine';

/** Each has its words, for the person, under `vault_pages.pdf.<reason>`. */
export const PDF_PAGES_PROBLEMS = [
    'too_large',
    'locked',
    'too_many_pages',
    'broken',
    'page_lost',
    'page_letters',
    'not_loaded',
] as const;

export type PdfPagesProblem = (typeof PDF_PAGES_PROBLEMS)[number];

export class PdfPagesRefused extends Error {
    constructor(
        readonly reason: PdfPagesProblem,
        /** What the words name: `page`, `max` (pages) or `mb`. */
        readonly values: Record<string, number> = {},
    ) {
        super(reason);
        this.name = 'PdfPagesRefused';
    }
}

export type PdfPage = {
    page: number;
    pages: number;
    /** A JPEG with a long side of 2000 px, the most the server takes (UploadLimits::MAX_EDGE_PX). */
    picture: Blob;
};

export type PdfPagesOptions = {
    /** The setting vault.item_max_pages. */
    maxPages: number;
    /** The setting uploads.max_original_mb; above 20 it changes nothing. */
    maxMb?: number;
    signal: AbortSignal;
};

/** Technical limits, not business values. A small phone cannot hold a larger file beside the picture of a page. */
const MAX_MB = 20;
const MB = 1024 * 1024;
const LONG_SIDE = 2000;
/** The server refuses a narrower picture (UploadLimits::MIN_SIDE_PX): nobody could read it. */
const MIN_SIDE = 200;
/** The quality of the server's own pictures. */
const QUALITY = 0.85;

const reasonOf = (error: unknown) =>
    (error as { reason?: unknown } | null)?.reason;

function toJpeg(canvas: HTMLCanvasElement): Promise<Blob> {
    return new Promise((resolve, reject) =>
        canvas.toBlob(
            (blob) =>
                blob ? resolve(blob) : reject(new Error('no memory left')),
            'image/jpeg',
            QUALITY,
        ),
    );
}

async function open(
    file: Blob,
    maxPages: number,
    signal: AbortSignal,
): Promise<OpenedPdf> {
    const engine = await import('@/kit/content/pdf-engine').catch(() => {
        throw new PdfPagesRefused('not_loaded');
    });

    try {
        const bytes = new Uint8Array(await file.arrayBuffer());
        signal.throwIfAborted();

        return await engine.openPdf(bytes, {
            maxPages,
            signal,
            onlyCertainLetters: true,
        });
    } catch (error) {
        if (signal.aborted) {
            throw signal.reason;
        }

        switch (reasonOf(error)) {
            case 'locked':
                throw new PdfPagesRefused('locked');
            case 'too_many_pages':
                throw new PdfPagesRefused('too_many_pages', { max: maxPages });
            default:
                // Also a file that went away between the pick and the reading.
                throw new PdfPagesRefused('broken');
        }
    }
}

async function drawPage(
    pdf: OpenedPdf,
    page: number,
    signal: AbortSignal,
): Promise<Blob> {
    const size: DrawOptions = { longSide: LONG_SIDE, signal };

    try {
        const { canvas } = await pdf.draw(page, size);

        try {
            if (Math.min(canvas.width, canvas.height) < MIN_SIDE) {
                throw new Error('too narrow to read');
            }

            const picture = await toJpeg(canvas);
            signal.throwIfAborted();

            return picture;
        } finally {
            // The memory of a picture goes at once this way, not when the browser finds the time.
            canvas.width = 0;
            canvas.height = 0;
        }
    } catch (error) {
        if (signal.aborted) {
            throw signal.reason;
        }

        throw new PdfPagesRefused(
            reasonOf(error) === 'letters' ? 'page_letters' : 'page_lost',
            { page },
        );
    }
}

export async function* pdfPages(
    file: Blob,
    { maxPages, maxMb = MAX_MB, signal }: PdfPagesOptions,
): AsyncGenerator<PdfPage, void, undefined> {
    signal.throwIfAborted();

    const mb = Math.min(maxMb, MAX_MB);

    if (file.size > mb * MB) {
        throw new PdfPagesRefused('too_large', { mb });
    }

    const pdf = await open(file, maxPages, signal);

    try {
        for (let page = 1; page <= pdf.pages; page++) {
            yield {
                page,
                pages: pdf.pages,
                picture: await drawPage(pdf, page, signal),
            };
        }
    } finally {
        pdf.close();
    }
}
