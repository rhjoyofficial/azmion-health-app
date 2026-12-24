// The worker that reads a PDF: pdf.js of our own build, and an ear for its warnings.
//
// pdf.js goes on after some losses and says so only in a warning here, inside the worker: a picture without its width is
// left out, a damaged letter becomes an empty one. The page outside would never know. So the warnings below, and no others,
// are told to it (pdf-engine.ts); the rest is dropped, as it was before. A warning names no page.
import 'pdfjs-dist/legacy/build/pdf.worker.min.mjs';

/** Words of pdf.js 6.5.438. Each has a file in pdf-reader.browser.test.ts that brings it out. */
const LOSSES = [
    'Image dimensions are missing',
    'Required "glyf" table is not found',
    'Charstring exceeds the execution limits',
    'Missing subrsIndex for',
    'Out of bounds subrIndex for',
    'Not enough parameters for',
    'Invalid fd index for glyph index',
    // A stamp, a note or a field of a form that cannot be read.
    '_parsedAnnotations:',
];

console.warn = (text: unknown) => {
    if (LOSSES.some((loss) => String(text).includes(loss))) {
        self.postMessage({ isLoss: true });
    }
};
