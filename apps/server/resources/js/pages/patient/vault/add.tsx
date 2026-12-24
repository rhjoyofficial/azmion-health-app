// PA-55 and PA-56, adding a paper (plan-WP-18 decisions 7 to 11): pick photos or one PDF, look at every
// page as it will be stored, write what it is, confirm. Nothing leaves the phone before "Confirm and
// upload"; what broke off goes on where it stopped. Only the shown page is a picture in the memory
// of the phone, the others stay small files.
import { Link, router } from '@inertiajs/react';
import type { Errors } from '@inertiajs/core';
import { FilePlus2, RefreshCw, Trash2, Upload } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import {
    AccountCard,
    useIntoView,
    wrapButton,
} from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { Progress } from '@/kit/feedback/spinner';
import { formatBytes } from '@/kit/forms/parse';
import { useI18n } from '@/kit/i18n/i18n';
import { PdfPagesRefused } from '@/lib/pdf-pages';
import { UploadBroke, VaultUpload } from '@/lib/vault-upload';
import type { VaultAddPageProps } from '@/types/vault-pages';
import { VaultFrame } from './parts/frame';
import { PageFrame } from './parts/page-frame';
import { PaperFields, paperBody, paperProblems } from './parts/paper-fields';
import type { PaperErrors, PaperValues } from './parts/paper-fields';
import { PhotoRefused, isPdf, preparePdf, preparePhoto } from './parts/prepare';

const MB = 1024 * 1024;

type Paper = {
    /** The pictures that will be sent. */
    pages: Blob[];
    /** What the person picked: one PDF, or a photo for each page. */
    files: File[];
    fromPdf: boolean;
};

type Work =
    | { doing: 'reading'; page: number; pages: number | null }
    | { doing: 'sending'; page: number }
    | { doing: 'saving' };

/** The list with `count` entries from `at` on taken out and `more` in their place. */
const splice = <T,>(list: T[], at: number, count: number, more: T[] = []) => [
    ...list.slice(0, at),
    ...more,
    ...list.slice(at + count),
];
const sizeOf = (files: Blob[]) =>
    files.reduce((sum, { size }) => sum + size, 0);

function PickButton({
    label,
    icon,
    accept,
    multiple = false,
    primary = false,
    onPick,
}: {
    label: string;
    icon: LucideIcon;
    accept: string[];
    multiple?: boolean;
    primary?: boolean;
    onPick: (files: File[]) => void;
}) {
    const input = useRef<HTMLInputElement>(null);

    return (
        <>
            <Button
                variant={primary ? 'primary' : 'secondary'}
                icon={icon}
                className={wrapButton}
                onClick={() => input.current?.click()}
            >
                {label}
            </Button>
            <input
                ref={input}
                type="file"
                hidden
                accept={accept.join(',')}
                multiple={multiple}
                onChange={(event) => {
                    const files = [...(event.target.files ?? [])];
                    // Emptied, so that the same file can be picked again.
                    event.target.value = '';

                    if (files.length > 0) {
                        onPick(files);
                    }
                }}
            />
        </>
    );
}

/** The picture of one page. Its address, and the memory behind it, go when the page is turned. */
function Preview({
    picture,
    page,
    className,
}: {
    picture: Blob;
    page: number;
    className: string;
}) {
    const { t } = useI18n();
    const show = useCallback(
        (image: HTMLImageElement) => {
            const address = URL.createObjectURL(picture);
            image.src = address;

            return () => URL.revokeObjectURL(address);
        },
        [picture],
    );

    return (
        <img
            ref={show}
            alt={t('vault_pages.add.alt', { page })}
            className={`h-auto max-w-none ${className}`}
        />
    );
}

export default function VaultAdd({
    personName,
    rules,
    openUrl,
    saveUrl,
    backUrl,
}: VaultAddPageProps) {
    const { t, digits } = useI18n();
    const [paper, setPaper] = useState<Paper | null>(null);
    const [open, setOpen] = useState(1);
    const [values, setValues] = useState<PaperValues>({
        title: '',
        kind: '',
        occurredOn: null,
    });
    const [errors, setErrors] = useState<PaperErrors>({});
    const [work, setWork] = useState<Work | null>(null);
    const [problem, setProblem] = useState<{
        title: string;
        hint: string;
    } | null>(null);
    const [upload] = useState(() => new VaultUpload(openUrl));
    const running = useRef<AbortController | null>(null);
    const heading = useRef<HTMLHeadingElement>(null);
    const problemPlace = useIntoView(problem);
    const picked = paper !== null;
    const photoTypes = rules.accept.filter((type) => type.startsWith('image/'));

    // Leaving the page ends the reading and the sending.
    useEffect(() => () => running.current?.abort(), []);

    // The button that was pressed is gone: the reader goes on at the pictures.
    useEffect(() => {
        if (picked) {
            heading.current?.focus();
        }
    }, [picked]);

    const begin = (first: Work): AbortSignal => {
        const controller = new AbortController();
        running.current?.abort();
        running.current = controller;
        setProblem(null);
        setWork(first);

        return controller.signal;
    };
    const stop = () => {
        running.current?.abort();
        upload.abandon();
        setWork(null);
    };

    const pickPdf = async (file: File) => {
        const signal = begin({ doing: 'reading', page: 1, pages: null });

        try {
            const pages = await preparePdf(file, rules, signal, (page, all) =>
                setWork({
                    doing: 'reading',
                    page: Math.min(page + 1, all),
                    pages: all,
                }),
            );
            setPaper({ pages, files: [file], fromPdf: true });
            setOpen(1);
            setValues((now) => ({ ...now, kind: now.kind || 'report' }));
            setWork(null);
        } catch (error) {
            if (signal.aborted) {
                return;
            }

            const { reason, values: named } =
                error instanceof PdfPagesRefused
                    ? error
                    : new PdfPagesRefused('broken');
            setProblem({
                title: t('vault_pages.add.pdf_refused'),
                hint: t(`vault_pages.pdf.${reason}`, named),
            });
            setWork(null);
        }
    };

    /** `at` = the place of a page that is taken again; without it the photos come at the end. */
    const pickPhotos = async (files: File[], at?: number) => {
        const now = paper ?? { pages: [], files: [], fromPdf: false };
        const total =
            now.pages.length + files.length - (at === undefined ? 0 : 1);

        if (total > rules.maxPages) {
            setProblem({
                title: t('vault_pages.add.not_added'),
                hint: t('vault_pages.add.too_many', { max: rules.maxPages }),
            });

            return;
        }

        const signal = begin({
            doing: 'reading',
            page: 1,
            pages: files.length,
        });
        const pages: Blob[] = [];

        for (const [index, file] of files.entries()) {
            setWork({
                doing: 'reading',
                page: index + 1,
                pages: files.length,
            });

            try {
                pages.push(await preparePhoto(file, rules));
            } catch (error) {
                if (signal.aborted) {
                    return;
                }

                const { reason, values: named } =
                    error instanceof PhotoRefused
                        ? error
                        : new PhotoRefused('unreadable');
                // None of this pick is added: a paper without one of its pages looks complete.
                setProblem({
                    title: t('vault_pages.add.photo_refused', {
                        file: file.name,
                    }),
                    hint: t(`vault_pages.photo.${reason}`, named),
                });
                setWork(null);

                return;
            }

            if (signal.aborted) {
                return;
            }
        }

        const place = at === undefined ? now.pages.length : at - 1;
        const without = at === undefined ? 0 : 1;
        setPaper({
            pages: splice(now.pages, place, without, pages),
            files: splice(now.files, place, without, files),
            fromPdf: false,
        });
        setOpen(place + 1);
        setWork(null);
    };

    const pick = (files: File[]) => {
        if (!files.some(isPdf)) {
            void pickPhotos(files);
        } else if (files.length === 1 && paper === null) {
            void pickPdf(files[0]);
        } else {
            setProblem({
                title: t('vault_pages.add.not_added'),
                hint: t('vault_pages.add.one_pdf'),
            });
        }
    };

    const removePage = () => {
        if (paper) {
            setPaper({
                ...paper,
                pages: splice(paper.pages, open - 1, 1),
                files: splice(paper.files, open - 1, 1),
            });
            setOpen(Math.min(open, paper.pages.length - 1));
        }
    };

    const save = (uploadId: string) => {
        setWork({ doing: 'saving' });
        router.post(
            saveUrl,
            { upload_id: uploadId, ...paperBody(values) },
            {
                preserveScroll: true,
                // A refused field comes back to this page: the pictures must still be here.
                preserveState: true,
                onError: (answer: Errors) => {
                    const { title, kind, occurred_on, ...other } = answer;

                    if (title || kind || occurred_on) {
                        setErrors({ title, kind, occurred_on });

                        return;
                    }

                    // The upload itself is refused: the next try sends the paper anew.
                    upload.forget();
                    const words = other.form ? null : Object.values(other)[0];

                    if (words) {
                        setProblem({
                            title: t('vault_pages.add.not_added'),
                            hint: words,
                        });
                    }
                },
                onFinish: () => setWork(null),
            },
        );
    };

    const send = async (ready: Paper) => {
        const missing = paperProblems(values, t);
        setErrors(missing);

        if (work || Object.keys(missing).length > 0) {
            return;
        }

        const signal = begin({ doing: 'sending', page: 1 });
        const [first] = ready.files;

        try {
            const uploadId = await upload.send(
                {
                    pages: ready.pages,
                    fromPdf: ready.fromPdf,
                    original:
                        ready.fromPdf && first.size <= rules.pdfOriginalMb * MB
                            ? first
                            : null,
                    originalBytes: sizeOf(ready.files),
                },
                {
                    signal,
                    onArrived: (page) =>
                        setWork({ doing: 'sending', page: page + 1 }),
                },
            );
            save(uploadId);
        } catch (error) {
            if (signal.aborted) {
                return;
            }

            const { words, page, refused, offline } =
                error instanceof UploadBroke
                    ? error
                    : new UploadBroke(null, null, false, false);

            if (page !== null) {
                setOpen(page);
            }

            setProblem({
                title:
                    page === null
                        ? t('vault_pages.add.not_added_yet')
                        : t(
                              refused
                                  ? 'vault_pages.add.page_refused'
                                  : 'vault_pages.add.page_lost',
                              { page },
                          ),
                hint: refused
                    ? (words ?? t('vault_pages.photo.unreadable'))
                    : `${words ?? t(offline ? 'vault_pages.failed.offline' : 'vault_pages.failed.server')} ${t('vault_pages.add.go_on')}`,
            });
            setWork(null);
        }
    };

    const total = paper?.pages.length ?? 0;
    const status =
        work === null
            ? ''
            : work.doing === 'reading'
              ? work.pages === null
                  ? t('vault_pages.add.opening')
                  : t('vault_pages.add.reading', {
                        page: work.page,
                        pages: work.pages,
                    })
              : work.doing === 'sending' && work.page <= total
                ? t('vault_pages.add.sending', {
                      page: work.page,
                      pages: total,
                  })
                : t('vault_pages.add.saving');
    const progress =
        work?.doing === 'reading' && work.pages !== null
            ? ((work.page - 1) / work.pages) * 100
            : work?.doing === 'sending'
              ? ((work.page - 1) / total) * 100
              : undefined;
    const reading = work?.doing === 'reading';

    return (
        <VaultFrame
            title={t('vault_pages.add.title')}
            documentTitle={t('vault_pages.add.title')}
            intro={t('vault_pages.add.intro', { name: personName })}
            backUrl={backUrl}
            failedWrite="add"
        >
            <div ref={problemPlace} className="empty:hidden">
                {problem ? (
                    <Alert tone="danger" announce title={problem.title}>
                        {problem.hint}
                    </Alert>
                ) : null}
            </div>

            {paper === null && !reading ? (
                <AccountCard
                    title={t('vault_pages.add.pick')}
                    description={t('vault_pages.add.pick_hint', {
                        mb: rules.originalMb,
                        pages: rules.maxPages,
                    })}
                >
                    <div>
                        <PickButton
                            primary
                            multiple
                            icon={FilePlus2}
                            label={t('vault_pages.add.choose')}
                            accept={rules.accept}
                            onPick={pick}
                        />
                    </div>
                </AccountCard>
            ) : null}

            {paper !== null && !reading ? (
                <>
                    <section
                        aria-label={t('vault_pages.viewer.label')}
                        className="flex min-w-0 flex-col gap-3"
                    >
                        <h2
                            ref={heading}
                            tabIndex={-1}
                            className="text-h2 text-text-primary"
                        >
                            {t('vault_pages.add.look')}
                        </h2>
                        <p className="text-body text-text-secondary">
                            {t('vault_pages.add.look_hint')}
                        </p>
                        <PageFrame page={open} total={total} onTurn={setOpen}>
                            {(width) => (
                                <Preview
                                    picture={paper.pages[open - 1]}
                                    page={open}
                                    className={width}
                                />
                            )}
                        </PageFrame>
                        <p className="text-body text-text-secondary">
                            {t('vault_pages.add.sizes', {
                                before: formatBytes(
                                    sizeOf(paper.files),
                                    digits,
                                ),
                                after: formatBytes(sizeOf(paper.pages), digits),
                            })}
                        </p>
                        {paper.fromPdf &&
                        paper.files[0].size > rules.pdfOriginalMb * MB ? (
                            <Alert
                                tone="info"
                                title={t('vault_pages.add.pdf_not_kept')}
                            >
                                {t('vault_pages.add.pdf_not_kept_hint', {
                                    mb: rules.pdfOriginalMb,
                                })}
                            </Alert>
                        ) : null}
                        {work === null ? (
                            <div className="flex flex-wrap gap-3">
                                {paper.fromPdf ? null : (
                                    <>
                                        {total < rules.maxPages ? (
                                            <PickButton
                                                multiple
                                                icon={FilePlus2}
                                                label={t(
                                                    'vault_pages.add.more',
                                                )}
                                                accept={photoTypes}
                                                onPick={pick}
                                            />
                                        ) : null}
                                        <PickButton
                                            icon={RefreshCw}
                                            label={t('vault_pages.add.again')}
                                            accept={photoTypes}
                                            onPick={([file]) =>
                                                void pickPhotos([file], open)
                                            }
                                        />
                                    </>
                                )}
                                {total > 1 && !paper.fromPdf ? (
                                    <Button
                                        variant="secondary"
                                        icon={Trash2}
                                        className={wrapButton}
                                        onClick={removePage}
                                    >
                                        {t('vault_pages.add.remove')}
                                    </Button>
                                ) : null}
                                <Button
                                    variant="ghost"
                                    className={wrapButton}
                                    onClick={() => {
                                        stop();
                                        setPaper(null);
                                        setProblem(null);
                                    }}
                                >
                                    {t('vault_pages.add.other')}
                                </Button>
                            </div>
                        ) : null}
                    </section>
                    <AccountCard title={t('vault_pages.item.details')}>
                        <form
                            noValidate
                            className="flex flex-col gap-4"
                            onSubmit={(event) => {
                                event.preventDefault();
                                void send(paper);
                            }}
                        >
                            <PaperFields
                                values={values}
                                onChange={setValues}
                                errors={errors}
                                disabled={work !== null}
                            />
                            <LimitLine sending={work?.doing === 'saving'} />
                            {work === null ? (
                                <div className="flex flex-wrap gap-3">
                                    <Button
                                        type="submit"
                                        icon={Upload}
                                        className={wrapButton}
                                    >
                                        {t('vault_pages.add.confirm')}
                                    </Button>
                                    <Button
                                        asChild
                                        variant="ghost"
                                        className={wrapButton}
                                    >
                                        <Link href={backUrl} onClick={stop}>
                                            {t('vault_pages.add.cancel')}
                                        </Link>
                                    </Button>
                                </div>
                            ) : null}
                        </form>
                    </AccountCard>
                </>
            ) : null}

            <div className="flex flex-col gap-3 empty:hidden">
                <p role="status" className="text-body text-text-primary">
                    {status}
                </p>
                {work ? <Progress value={progress} label={status} /> : null}
                {work?.doing === 'sending' ? (
                    <p className="text-body text-text-secondary">
                        {t('vault_pages.add.stay_online')}
                    </p>
                ) : null}
                {work && work.doing !== 'saving' ? (
                    <Button
                        variant="ghost"
                        className={`self-start ${wrapButton}`}
                        onClick={stop}
                    >
                        {t('vault_pages.add.stop')}
                    </Button>
                ) : null}
            </div>
        </VaultFrame>
    );
}
