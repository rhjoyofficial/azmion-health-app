// PdfViewer: the ONE way a person reads somebody else's PDF in our pages (plan-WP-11 R13; used by the
// review of doctors and by the vault of WP-18). The pages are drawn as pictures, one at a time. There
// is no download, no frame, no new tab and no link: the file itself never reaches the reader's computer
// as a file. The address is the short signed one of the audited route; one opening asks it once.
//
// The drawing part (pdf.js, Apache-2.0) is loaded when a document is opened, never with the page: import this
// file by its own path, it is not in the barrel of the folder.
import { ChevronLeft, ChevronRight, Scan, ZoomIn, ZoomOut } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { Button } from '@/kit/actions/button';
import { IconButton } from '@/kit/actions/icon-button';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { noteAnswer, noteRedirect } from '@/lib/forget-history';
import { cn } from '@/lib/utils';
import type { OpenedPdf } from './pdf-engine';

export type PdfViewerProps = {
    /** The signed address of our own route. Never an address on another host. */
    url: string;
    /** What the document is, in words of the page ("Medical degree"). Not the name of the file. */
    label: string;
    /** A document with more pages is refused, and none of them is drawn. */
    maxPages: number;
    maxBytes?: number;
    /** Asks the caller for a new address, once the time of this one is over. */
    onRenew?: () => void;
    className?: string;
};

type Problem =
    | 'broken'
    | 'ended'
    | 'locked'
    | 'lost'
    | 'too_large'
    | 'too_many_pages';

class Trouble extends Error {
    constructor(readonly reason: Problem) {
        super(reason);
    }
}

const ENGINE_PROBLEMS: readonly string[] = [
    'locked',
    'too_many_pages',
    'broken',
] satisfies Problem[];

/** Above every upload limit the settings allow for a document; a guard for the reader's memory. */
const MAX_BYTES = 50 * 1024 * 1024;
const ZOOMS = [1, 1.25, 1.5, 2, 3, 4];

/** The address, when it is one of our own host. */
function ownAddress(url: string): string | null {
    try {
        const full = new URL(url, window.location.href);

        return full.origin === window.location.origin ? full.href : null;
    } catch {
        return null;
    }
}

/** The body, read piece by piece, so that a file larger than the limit is never held whole. */
async function readBytes(
    response: Response,
    maxBytes: number,
): Promise<Uint8Array> {
    if (Number(response.headers.get('content-length') ?? 0) > maxBytes) {
        throw new Trouble('too_large');
    }

    const reader = response.body?.getReader();
    const parts: Uint8Array[] = [];
    let size = 0;

    while (reader) {
        const { done, value } = await reader.read();

        if (done) {
            break;
        }

        size += value.length;

        if (size > maxBytes) {
            void reader.cancel();

            throw new Trouble('too_large');
        }

        parts.push(value);
    }

    const bytes = new Uint8Array(size);
    let at = 0;

    for (const part of parts) {
        bytes.set(part, at);
        at += part.length;
    }

    return bytes;
}

async function openDocument(
    url: string,
    { maxPages, maxBytes }: { maxPages: number; maxBytes: number },
    signal: AbortSignal,
): Promise<OpenedPdf> {
    const address = ownAddress(url);

    if (address === null) {
        throw new Trouble('broken');
    }

    // Both at once: the reader waits for the longer one, not for the sum.
    const [bytes, { openPdf }] = await Promise.all([
        fetch(address, {
            credentials: 'same-origin',
            cache: 'no-store',
            // Never followed. The routes of our files send on only to the sign-in page, when the login is over.
            redirect: 'manual',
            referrerPolicy: 'no-referrer',
            signal,
        }).then((response) => {
            noteAnswer(response);

            if (noteRedirect(response)) {
                throw new Trouble('ended');
            }
            if ([401, 403, 404, 410].includes(response.status)) {
                throw new Trouble('ended');
            }
            if (!response.ok) {
                throw new Trouble('lost');
            }

            return readBytes(response, maxBytes);
        }),
        import('./pdf-engine'),
    ]);

    return openPdf(bytes, { maxPages, signal });
}

function problemOf(error: unknown): Problem {
    if (error instanceof Trouble) {
        return error.reason;
    }

    const reason = (error as { reason?: unknown } | null)?.reason;

    // What the engine says; anything else is a request or a script that did not arrive.
    return typeof reason === 'string' && ENGINE_PROBLEMS.includes(reason)
        ? (reason as Problem)
        : 'lost';
}

function empty(canvas: HTMLCanvasElement | null | undefined) {
    if (canvas) {
        // The memory of a picture goes at once this way, not when the browser finds the time.
        canvas.width = 0;
        canvas.height = 0;
        canvas.remove();
    }
}

/** `doubtful`: the page is there, and some of its letters may not be the ones that were written. */
type PageState = 'drawing' | 'ready' | 'doubtful' | 'failed';

/** One page as a picture in its place. The page before is emptied when the new one is ready. */
function PdfPage({
    pdf,
    page,
    zoom,
    name,
    state,
    onState,
}: {
    pdf: OpenedPdf;
    page: number;
    zoom: number;
    name: string;
    state: PageState;
    onState: (state: PageState) => void;
}) {
    const place = useRef<HTMLDivElement>(null);
    const shown = useRef<HTMLCanvasElement | null>(null);
    const tell = useRef(onState);
    const [share, setShare] = useState(1);

    useEffect(() => {
        tell.current = onState;
    });

    useEffect(() => {
        const stop = new AbortController();
        const width = place.current?.parentElement?.clientWidth || 800;

        pdf.draw(page, {
            width,
            zoom,
            ratio: Math.min(window.devicePixelRatio || 1, 2),
            signal: stop.signal,
        }).then(
            (drawn) => {
                if (stop.signal.aborted) {
                    empty(drawn.canvas);

                    return;
                }

                empty(shown.current);
                shown.current = drawn.canvas;
                drawn.canvas.className = 'block h-auto w-full';
                place.current?.append(drawn.canvas);
                setShare(drawn.share);
                tell.current(drawn.lettersUncertain ? 'doubtful' : 'ready');
            },
            () => {
                if (!stop.signal.aborted) {
                    empty(shown.current);
                    shown.current = null;
                    tell.current('failed');
                }
            },
        );

        return () => stop.abort();
    }, [pdf, page, zoom]);

    useEffect(
        () => () => {
            empty(shown.current);
            shown.current = null;
        },
        [],
    );

    return (
        <div
            ref={place}
            role="img"
            aria-label={name}
            aria-busy={state === 'drawing' || undefined}
            hidden={state === 'failed'}
            className="mx-auto shadow-card"
            style={{ width: `${share * zoom * 100}%` }}
        />
    );
}

function Reader({ pdf, label }: { pdf: OpenedPdf; label: string }) {
    const { t } = useI18n();
    const format = useFormat();
    const keysId = useId();
    const [page, setPage] = useState(1);
    const [zoom, setZoom] = useState(1);
    const [state, setState] = useState<PageState>('drawing');
    const step = ZOOMS.indexOf(zoom);
    const place = {
        page: format.number(page),
        pages: format.number(pdf.pages),
    };

    const goTo = (next: number) => {
        const wanted = Math.min(Math.max(next, 1), pdf.pages);

        if (wanted !== page) {
            setPage(wanted);
            setState('drawing');
        }
    };
    const zoomTo = (next: number) => {
        const wanted = ZOOMS[Math.min(Math.max(next, 0), ZOOMS.length - 1)]!;

        if (wanted !== zoom) {
            setZoom(wanted);
            setState('drawing');
        }
    };

    const onKeyDown = (event: KeyboardEvent<HTMLElement>) => {
        // With Ctrl, Alt or the command key a key belongs to the browser.
        if (event.ctrlKey || event.altKey || event.metaKey) {
            return;
        }

        const act = {
            PageDown: () => goTo(page + 1),
            PageUp: () => goTo(page - 1),
            Home: () => goTo(1),
            End: () => goTo(pdf.pages),
            '+': () => zoomTo(step + 1),
            '=': () => zoomTo(step + 1),
            '-': () => zoomTo(step - 1),
            '0': () => zoomTo(0),
        }[event.key];

        if (act) {
            event.preventDefault();
            act();
        }
    };

    return (
        <div className="flex flex-col gap-2">
            {/* Two places of one page: a region each, so a reader can go from one to the other. */}
            <section
                aria-label={t('content.pdf.controls')}
                className="flex flex-wrap items-center justify-between gap-2"
            >
                <div className="flex items-center gap-1">
                    <IconButton
                        icon={ChevronLeft}
                        label={t('content.pdf.previous')}
                        onClick={() => goTo(page - 1)}
                        disabled={page === 1}
                    />
                    <span className="text-label text-text-primary">
                        {t('content.pdf.page', place)}
                    </span>
                    <IconButton
                        icon={ChevronRight}
                        label={t('content.pdf.next')}
                        onClick={() => goTo(page + 1)}
                        disabled={page === pdf.pages}
                    />
                </div>
                <div className="flex items-center gap-1">
                    <IconButton
                        icon={ZoomOut}
                        label={t('content.pdf.smaller')}
                        onClick={() => zoomTo(step - 1)}
                        disabled={step === 0}
                    />
                    <span className="min-w-12 text-center text-label text-text-primary">
                        {`${format.number(zoom * 100)}%`}
                    </span>
                    <IconButton
                        icon={ZoomIn}
                        label={t('content.pdf.larger')}
                        onClick={() => zoomTo(step + 1)}
                        disabled={step === ZOOMS.length - 1}
                    />
                    <IconButton
                        icon={Scan}
                        label={t('content.pdf.fit')}
                        onClick={() => zoomTo(0)}
                        disabled={step === 0}
                    />
                </div>
            </section>
            <p role="status" className="sr-only">
                {state === 'drawing'
                    ? t('content.pdf.drawing', place)
                    : state !== 'failed'
                      ? t('content.pdf.page', place)
                      : ''}
            </p>
            {state === 'doubtful' ? (
                <Alert
                    tone="warning"
                    title={t('content.pdf.letters_uncertain')}
                    announce
                />
            ) : null}
            {/* It scrolls, so the keyboard must reach it (WCAG 2.1.1); its arrow keys turn the page. */}
            {/* oxlint-disable-next-line jsx-a11y/no-noninteractive-element-interactions */}
            <section
                aria-label={t('content.pdf.region', { label })}
                aria-describedby={keysId}
                // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex
                tabIndex={0}
                onKeyDown={onKeyDown}
                className="relative max-h-[75vh] min-h-48 overflow-auto rounded-md border border-border-default bg-surface-sunken p-2"
            >
                <p id={keysId} className="sr-only">
                    {t('content.pdf.keys')}
                </p>
                <PdfPage
                    pdf={pdf}
                    page={page}
                    zoom={zoom}
                    name={t('content.pdf.picture', { label, ...place })}
                    state={state}
                    onState={setState}
                />
                {state === 'failed' ? (
                    <StateBlock
                        kind="error"
                        title={t('content.pdf.page_failed.title', place)}
                        message={t('content.pdf.page_failed.message')}
                    />
                ) : null}
            </section>
        </div>
    );
}

function Opening({
    url,
    label,
    maxPages,
    maxBytes = MAX_BYTES,
    onRenew,
}: PdfViewerProps) {
    const { t } = useI18n();
    const format = useFormat();
    const [attempt, setAttempt] = useState(0);
    const [pdf, setPdf] = useState<OpenedPdf | null>(null);
    const [problem, setProblem] = useState<Problem | null>(null);

    useEffect(() => {
        const stop = new AbortController();
        let opened: OpenedPdf | null = null;

        openDocument(url, { maxPages, maxBytes }, stop.signal).then(
            (answer) => {
                if (stop.signal.aborted) {
                    answer.close();

                    return;
                }

                opened = answer;
                setPdf(answer);
            },
            (error: unknown) => {
                if (!stop.signal.aborted) {
                    setProblem(problemOf(error));
                    // Whatever is still on its way is of no use any more.
                    stop.abort();
                }
            },
        );

        return () => {
            stop.abort();
            opened?.close();
        };
    }, [url, maxPages, maxBytes, attempt]);

    if (problem !== null) {
        const again =
            problem === 'lost'
                ? {
                      words: t('content.pdf.try_again'),
                      run: () => {
                          setProblem(null);
                          setAttempt(attempt + 1);
                      },
                  }
                : problem === 'ended' && onRenew
                  ? { words: t('content.pdf.open_again'), run: onRenew }
                  : null;

        return (
            <div className="flex flex-col items-center pb-6">
                <StateBlock
                    kind="error"
                    title={t(`content.pdf.problem.${problem}.title`)}
                    message={t(`content.pdf.problem.${problem}.message`, {
                        pages: format.number(maxPages),
                    })}
                    className="pb-4"
                />
                {again ? (
                    <Button variant="secondary" onClick={again.run}>
                        {again.words}
                    </Button>
                ) : null}
            </div>
        );
    }

    return pdf ? (
        <Reader pdf={pdf} label={label} />
    ) : (
        <StateBlock
            kind="loading"
            skeleton="card"
            rows={1}
            title={t('content.pdf.opening')}
        />
    );
}

export function PdfViewer({ className, ...props }: PdfViewerProps) {
    return (
        <div className={cn('min-w-0', className)}>
            {/* Another address is another document: everything starts again. */}
            <Opening key={props.url} {...props} />
        </div>
    );
}
