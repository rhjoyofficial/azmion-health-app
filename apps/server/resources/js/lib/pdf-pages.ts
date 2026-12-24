// Opens a PDF in the patient's browser, to turn its pages into pictures (plan-WP-18 decision 7). The
// only file that names pdf.js. The library is loaded when a PDF was picked, not before: it weighs
// about as much as the rest of the page.
//
// The legacy build on purpose: it also runs on the older phones our patients have.
import type { PDFDocumentProxy } from 'pdfjs-dist';
import type { DocumentInitParameters } from 'pdfjs-dist/types/src/display/api';
import { PDFJS_FOLDER, PDFJS_WORKER } from './pdf-files';

/** A page scanned at 600 dots an inch has 35 million pixels; a phone cannot hold much more. */
export const MAX_IMAGE_PIXELS = 36_000_000;

/** Where our own build keeps the files of pdf.js; on the address this script came from. */
function pdfjsUrl(path: string): string {
    return new URL(
        `${import.meta.env.BASE_URL}${PDFJS_FOLDER}${path}`,
        import.meta.url,
    ).href;
}

/**
 * How a stranger's PDF is opened. The return type is the library's own: an option the pinned version
 * does not know fails the type check instead of being ignored. There is no switch against eval any
 * more: this version holds no eval (pdf-pages.test.ts reads its files).
 */
export function pdfOptions(data: Uint8Array): DocumentInitParameters {
    return {
        data,
        enableXfa: false,
        // A page that cannot be read whole is refused. Without this a picture that is left out (broken,
        // or above the limit) would give a page with a hole and nobody would know.
        stopAtErrors: true,
        maxImageSize: MAX_IMAGE_PIXELS,
        cMapUrl: pdfjsUrl('cmaps/'),
        cMapPacked: true,
        standardFontDataUrl: pdfjsUrl('standard_fonts/'),
        wasmUrl: pdfjsUrl('wasm/'),
        iccUrl: pdfjsUrl('iccs/'),
        // A report that names a font without carrying it (old Bangla fonts) is right only with the
        // reader's own copy of that font. It is never fetched from anywhere.
        useSystemFonts: true,
        // Errors only: warnings can quote the document.
        verbosity: 0,
    };
}

/**
 * The opened PDF. Rejects with a `PasswordException` (by `name`) for a locked file. Call
 * `loadingTask.destroy()` on it when done: that ends the worker and frees its memory.
 */
export async function openPdf(data: Uint8Array): Promise<PDFDocumentProxy> {
    const pdfjs = await import('pdfjs-dist/legacy/build/pdf.mjs');
    pdfjs.GlobalWorkerOptions.workerSrc = pdfjsUrl(PDFJS_WORKER);

    return pdfjs.getDocument(pdfOptions(data)).promise;
}
