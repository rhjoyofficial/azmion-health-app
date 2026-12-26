// Sending a paper (plan-WP-18 decisions 9 and 11), after the person has confirmed it and not before:
// open the upload, the pages one by one, then the original PDF. What has arrived is remembered, so a
// line that broke off costs one page, not the whole paper; the same page sent twice is kept once.
import { requestJson } from '@/kit/admin/request-json';
import type { JsonFailure } from '@/kit/admin/request-json';
import type {
    UploadOpened,
    UploadOriginalKept,
    UploadPageKept,
} from '@/types/vault-pages';

export type PaperToSend = {
    /** The pictures as the person saw them, in order. */
    pages: Blob[];
    fromPdf: boolean;
    /** The PDF itself; null = made of photos, or too large to be kept. */
    original: Blob | null;
    /** What the person picked, in bytes: shown later, never a limit. */
    originalBytes: number;
};

export class UploadBroke extends Error {
    constructor(
        /** The words of the server for the person; null = it gave none. */
        readonly words: string | null,
        /** The page that did not arrive; null = it was not about one page. */
        readonly page: number | null,
        /** This picture will never be taken: the person must replace it. */
        readonly refused: boolean,
        /** The line was dead; false = there was an answer, perhaps without words for the person. */
        readonly offline: boolean,
        /** Nobody is signed in any more: nothing was looked at, and only a new sign-in helps. */
        readonly signedOut = false,
        /** The same press can work now: the words may ask for it. */
        readonly pressAgain = true,
        /** There is no such place for this person (any more): the right has ended, or somebody else is signed in now. */
        readonly gone = false,
    ) {
        super('upload broke');
        this.name = 'UploadBroke';
    }
}

/** All pages have arrived, the original PDF has not: the person says whether the paper is made without it. */
export class OriginalNotArrived extends Error {
    constructor() {
        super('original not arrived');
        this.name = 'OriginalNotArrived';
    }
}

/** The server is busy with other pages: the same request works a little later. */
const BUSY = ['busy_try_again', 'one_upload_at_a_time'];
/** A refusal of one page; the upload stays open for a better one. */
const THIS_PAGE_ONLY = [
    'page_too_large',
    'page_too_wide',
    'image_too_small',
    'cannot_reach_target',
];
/** The pauses before a page is sent once more. */
export const PAUSES_MS = [2_000, 5_000, 10_000];

const withoutAnswer = ({ status }: JsonFailure) =>
    status === 0 || status >= 500;
/** The login is over, or its cookies are gone. The sign-in page counts as a 401 (kit/admin/request-json.ts). */
const isSignedOut = ({ status }: JsonFailure) =>
    status === 401 || status === 419;
/** The server says the same for an upload that is over and for a person who may not add here. */
const isGone = ({ status }: JsonFailure) => status === 404 || status === 403;
/** A used-up limit: the server never looked at the file. */
const NOT_LOOKED_AT = 429;
const wordsOf = ({ errors, code, message }: JsonFailure) =>
    Object.values(errors)[0] ?? (code === null ? null : message);

function pause(ms: number, signal: AbortSignal): Promise<void> {
    return new Promise((resolve, reject) => {
        const stop = () => {
            clearTimeout(timer);
            reject(signal.reason as Error);
        };
        const timer = setTimeout(() => {
            signal.removeEventListener('abort', stop);
            resolve();
        }, ms);
        signal.addEventListener('abort', stop, { once: true });
    });
}

function fileBody(file: Blob, name: string, pageNo?: number): FormData {
    const body = new FormData();

    if (pageNo !== undefined) {
        body.append('page_no', String(pageNo));
    }

    // A fixed name: the person's own file name can name an illness.
    body.append('file', file, name);

    return body;
}

async function post<T>(
    url: string,
    body: Record<string, unknown> | FormData,
    signal: AbortSignal,
    pauses: number[],
    page: number | null = null,
) {
    for (let attempt = 0; ; attempt++) {
        const result = await requestJson<T>(url, { body, signal });
        signal.throwIfAborted();

        if (!result.ok && isSignedOut(result)) {
            throw new UploadBroke(null, page, false, false, true);
        }

        if (
            result.ok ||
            attempt >= pauses.length ||
            !(withoutAnswer(result) || BUSY.includes(result.code ?? ''))
        ) {
            return result;
        }

        await pause(pauses[attempt], signal);
    }
}

type OnTheWay = { signal: AbortSignal; onArrived: (pages: number) => void };

/** One paper on its way. `send` again after a break: only what is missing goes. */
export class VaultUpload {
    private opened: UploadOpened | null = null;
    private count = 0;
    private originalAnswered = false;
    private readonly arrived = new Set<number>();
    /**
     * Every picture whose sending was tried. Without an answer nobody knows whether it arrived, and a page number that
     * has arrived keeps its picture on the server: the person would confirm one picture and store another.
     */
    private readonly tried = new Map<number, Blob>();
    private triedOriginal: Blob | null = null;

    constructor(private readonly openUrl: string) {}

    /** Gives the id of the upload when everything has arrived; throws UploadBroke, OriginalNotArrived, or the reason of the abort. */
    async send(paper: PaperToSend, way: OnTheWay): Promise<string> {
        if (!this.isStill(paper)) {
            this.abandon();
        }

        try {
            return await this.sendAll(paper, way);
        } catch (error) {
            // A page was told that there is no such upload. Opening a new one tells what it was: the upload alone, and
            // then the paper goes anew, or the right to add here.
            if (
                error instanceof UploadBroke &&
                error.gone &&
                error.page !== null
            ) {
                return this.sendAll(paper, way);
            }

            throw error;
        }
    }

    private async sendAll(
        paper: PaperToSend,
        { signal, onArrived }: OnTheWay,
    ): Promise<string> {
        const { uploadId, pagesUrl, originalUrl } =
            this.opened ?? (await this.open(paper, signal));

        for (const [index, picture] of paper.pages.entries()) {
            const page = index + 1;

            if (!this.arrived.has(page)) {
                await this.sendPage(pagesUrl, page, picture, signal);
            }

            onArrived(page);
        }

        if (paper.original && originalUrl && !this.originalAnswered) {
            this.triedOriginal = paper.original;
            const result = await post<UploadOriginalKept>(
                originalUrl,
                fileBody(paper.original, 'original.pdf'),
                signal,
                PAUSES_MS,
            );

            if (
                !result.ok &&
                (withoutAnswer(result) || result.status === NOT_LOOKED_AT)
            ) {
                throw new OriginalNotArrived();
            }

            // Kept or refused, the pages are what counts: the page of the paper says which it was.
            this.originalAnswered = true;
        }

        return uploadId;
    }

    /** The person wants the paper without its original PDF: the next `send` does not wait for it. */
    goWithoutOriginal(): void {
        this.originalAnswered = true;
    }

    /** The upload is over on the server's side: the next `send` starts a new one. */
    forget(): void {
        this.opened = null;
        this.originalAnswered = false;
        this.triedOriginal = null;
        this.arrived.clear();
        this.tried.clear();
    }

    /** The person gives up. If this request is lost, the server clears the upload after a day. */
    abandon(): void {
        if (this.opened) {
            void requestJson(this.opened.abandonUrl, { method: 'DELETE' });
        }

        this.forget();
    }

    /** The same paper as before, but for pages that were never sent, or that the server refused. */
    private isStill({ pages, original }: PaperToSend): boolean {
        return (
            this.opened !== null &&
            this.count === pages.length &&
            (this.triedOriginal === null || this.triedOriginal === original) &&
            [...this.tried].every(([page, sent]) => pages[page - 1] === sent)
        );
    }

    private async open(paper: PaperToSend, signal: AbortSignal) {
        // Not sent again by itself: every opened upload counts against the person's limit.
        const result = await post<UploadOpened>(
            this.openUrl,
            {
                page_count: paper.pages.length,
                from_pdf: paper.fromPdf,
                original_bytes: paper.originalBytes,
            },
            signal,
            [],
        );

        if (!result.ok) {
            throw new UploadBroke(
                wordsOf(result),
                null,
                false,
                result.status === 0,
                false,
                // A no in words about the paper as it is, or about a limit, is the same no at the next press.
                withoutAnswer(result) ||
                    BUSY.includes(result.code ?? '') ||
                    wordsOf(result) === null,
                isGone(result),
            );
        }

        this.opened = result.data;
        this.count = paper.pages.length;

        return result.data;
    }

    private async sendPage(
        url: string,
        page: number,
        picture: Blob,
        signal: AbortSignal,
    ): Promise<void> {
        this.tried.set(page, picture);
        const result = await post<UploadPageKept>(
            url,
            fileBody(picture, 'page.jpg', page),
            signal,
            PAUSES_MS,
            page,
        );

        if (result.ok) {
            this.arrived.add(page);

            return;
        }

        const thisPageOnly = THIS_PAGE_ONLY.includes(result.code ?? '');

        if (thisPageOnly) {
            this.tried.delete(page);
        }

        // Any other "no" about a file or an upload that is gone ends this upload on the server too.
        if (!thisPageOnly && [403, 404, 409, 422].includes(result.status)) {
            this.forget();
        }

        throw new UploadBroke(
            wordsOf(result),
            page,
            result.status === 422,
            result.status === 0,
            false,
            result.status !== NOT_LOOKED_AT ||
                BUSY.includes(result.code ?? '') ||
                wordsOf(result) === null,
            isGone(result),
        );
    }
}
