// The pinned pdf.js and the files it reads while it works (plan-WP-18 decision 7). No import of the
// library here: the build script and the page both need these names, and only pdf-pages.ts loads it.

/** Pinned in package.json too; pdf-pages.test.ts holds the two together. */
export const PDFJS_VERSION = '6.5.438';

/** Folder of our own build (and of the dev server); a new version gets new addresses. */
export const PDFJS_FOLDER = `pdfjs/${PDFJS_VERSION}/`;

export const PDFJS_WORKER = 'pdf.worker.js';

/**
 * Letter tables, the 14 standard fonts, picture decoders, a colour profile. Without them a scanned
 * report or a PDF without its own fonts comes out blank or with wrong letters.
 */
export const PDFJS_RESOURCES = [
    'cmaps',
    'standard_fonts',
    'wasm',
    'iccs',
] as const;
