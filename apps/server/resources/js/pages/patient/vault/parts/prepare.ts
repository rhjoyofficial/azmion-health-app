// What a person picks becomes pages: JPEG pictures under the size the server stores (plan-WP-18
// decisions 7, 8 and 10). All of it happens on the phone, before anything is sent. A photo is
// always drawn anew, so the place and the camera in its data stay on the phone.
import { reduceImage } from '@/kit/forms/reduce-image';
import { PdfPagesRefused, pdfPages } from '@/lib/pdf-pages';
import type { UploadRules } from '@/types/vault-pages';

const MB = 1024 * 1024;
/** UploadLimits::MAX_EDGE_PX and MIN_SIDE_PX: the server refuses a longer and a narrower picture. */
const LONG_SIDE = 2000;
const MIN_SIDE = 200;
/** The quality of the server's own pictures: what is seen here is close to what is stored. */
const QUALITIES = [0.85];
/** Two encoders do not give the same size at the same quality: a tenth is kept free. */
const AIM = 0.9;

export type PhotoProblem =
    | 'type'
    | 'too_large'
    | 'unreadable'
    | 'too_small'
    | 'stays_large';

/** Each has its words under `vault_pages.photo.<reason>`. */
export class PhotoRefused extends Error {
    constructor(
        readonly reason: PhotoProblem,
        readonly values: Record<string, number> = {},
    ) {
        super(reason);
        this.name = 'PhotoRefused';
    }
}

export const isPdf = (file: File) => file.type === 'application/pdf';

function reduce(picture: Blob, { targetBytes, minEdgePx }: UploadRules) {
    return reduceImage(
        picture,
        Math.floor(targetBytes * AIM),
        LONG_SIDE,
        QUALITIES,
        minEdgePx,
    );
}

export async function preparePhoto(
    file: File,
    rules: UploadRules,
): Promise<Blob> {
    // Some phones give no type at all: then the picture itself decides.
    if (file.type !== '' && !file.type.startsWith('image/')) {
        throw new PhotoRefused('type');
    }

    if (file.size > rules.originalMb * MB) {
        throw new PhotoRefused('too_large', { mb: rules.originalMb });
    }

    let reduced: Blob;
    let shortSide: number;

    try {
        reduced = await reduce(file, rules);
        const bitmap = await createImageBitmap(reduced);
        shortSide = Math.min(bitmap.width, bitmap.height);
        bitmap.close();
    } catch {
        // A type this phone cannot read (HEIC), a damaged file, or a picture too big for its memory.
        throw new PhotoRefused('unreadable');
    }

    if (shortSide < MIN_SIDE) {
        throw new PhotoRefused('too_small');
    }

    if (reduced.size > rules.targetBytes) {
        throw new PhotoRefused('stays_large');
    }

    return reduced;
}

/** Every page of a PDF, or PdfPagesRefused for the whole of it: a report without a page looks complete. */
export async function preparePdf(
    file: File,
    rules: UploadRules,
    signal: AbortSignal,
    onPage: (page: number, pages: number) => void,
): Promise<Blob[]> {
    const ready: Blob[] = [];
    const drawn = pdfPages(file, {
        maxPages: rules.maxPages,
        maxMb: rules.originalMb,
        signal,
    });

    for await (const { page, pages, picture } of drawn) {
        let small = picture;

        if (picture.size > rules.targetBytes * AIM) {
            small = await reduce(picture, rules).catch(() => {
                throw new PdfPagesRefused('page_lost', { page });
            });
            signal.throwIfAborted();
        }

        if (small.size > rules.targetBytes) {
            throw new PdfPagesRefused('page_lost', { page });
        }

        ready.push(small);
        onPage(page, pages);
    }

    return ready;
}
