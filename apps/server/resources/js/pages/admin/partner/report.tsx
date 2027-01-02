// AD-64: a lab adds the report of one order (plan-WP-22 decisions 15 and 16). The pages are made small here, sent one by one and drawn
// again by the server, as for every upload. Whose report it is stands in large letters, and the button needs a tick beside that name.
import { router, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { Checkbox } from '@/kit/forms/checkbox';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import { PdfPagesRefused } from '@/lib/pdf-pages';
import { UploadBroke, VaultUpload } from '@/lib/vault-upload';
import {
    PhotoRefused,
    isPdf,
    preparePdf,
    preparePhoto,
} from '@/pages/patient/vault/parts/prepare';
import type { PartnerReportPage } from '@/types/service-pages';

type Picked = { pages: Blob[]; bytes: number };
type Work = { doing: 'reading' | 'sending'; page: number } | null;

export default function PartnerReport(props: PartnerReportPage) {
    const { t } = useI18n();
    const format = useFormat();
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const { rules, patient } = props;
    const [picked, setPicked] = useState<Picked | null>(null);
    const [isSure, setIsSure] = useState(false);
    const [work, setWork] = useState<Work>(null);
    const [problem, setProblem] = useState<string | null>(null);
    const [upload] = useState(() => new VaultUpload(props.openUrl));
    const running = useRef<AbortController | null>(null);
    const input = useRef<HTMLInputElement>(null);
    const name = patient.name ?? t('partner_desk.unknown');

    // Leaving the page ends the reading and the sending.
    useEffect(() => () => running.current?.abort(), []);

    const begin = () => {
        running.current?.abort();
        running.current = new AbortController();
        setProblem(null);

        return running.current.signal;
    };

    const pick = async (files: File[]) => {
        const hasPdf = files.some(isPdf);

        if (hasPdf && files.length > 1) {
            setProblem(t('partner_desk.report.one_pdf'));

            return;
        }

        if (files.length > rules.maxPages) {
            setProblem(
                t('partner_desk.report.too_many', { max: rules.maxPages }),
            );

            return;
        }

        const signal = begin();
        setIsSure(false);
        setWork({ doing: 'reading', page: 1 });

        try {
            const pages: Blob[] = [];

            if (hasPdf) {
                pages.push(
                    ...(await preparePdf(files[0], rules, signal, (page) =>
                        setWork({ doing: 'reading', page }),
                    )),
                );
            } else {
                for (const [index, file] of files.entries()) {
                    setWork({ doing: 'reading', page: index + 1 });
                    pages.push(await preparePhoto(file, rules));
                    signal.throwIfAborted();
                }
            }

            setPicked({
                pages,
                bytes: files.reduce((sum, { size }) => sum + size, 0),
            });
            setWork(null);
        } catch (error) {
            if (signal.aborted) {
                return;
            }

            // None of this pick is added: a report without one of its pages looks complete.
            setPicked(null);
            setProblem(
                error instanceof PdfPagesRefused
                    ? t(`vault_pages.pdf.${error.reason}`, error.values)
                    : error instanceof PhotoRefused
                      ? t(`vault_pages.photo.${error.reason}`, error.values)
                      : t('vault_pages.photo.unreadable'),
            );
            setWork(null);
        }
    };

    /** The internet is named only when nothing answered. */
    const whyItBroke = (error: unknown): string => {
        if (!(error instanceof UploadBroke)) {
            return t('partner_desk.report.our_side');
        }

        if (error.signedOut) {
            return t('partner_desk.report.signed_out');
        }

        if (error.words !== null) {
            return error.words;
        }

        if (error.gone) {
            return t('partner_desk.report.closed');
        }

        return t(
            error.offline
                ? 'partner_desk.report.again'
                : 'partner_desk.report.our_side',
        );
    };

    const send = async () => {
        if (picked === null) {
            return;
        }

        const signal = begin();
        setWork({ doing: 'sending', page: 1 });

        try {
            const uploadId = await upload.send(
                {
                    pages: picked.pages,
                    fromPdf: false,
                    original: null,
                    originalBytes: picked.bytes,
                },
                {
                    signal,
                    onArrived: (page) =>
                        setWork({
                            doing: 'sending',
                            page: Math.min(page + 1, picked.pages.length),
                        }),
                },
            );
            router.post(
                props.saveUrl,
                { upload_id: uploadId },
                {
                    preserveState: true,
                    onError: () => upload.forget(),
                    onFinish: () => setWork(null),
                },
            );
        } catch (error) {
            if (signal.aborted) {
                return;
            }

            setWork(null);
            setProblem(whyItBroke(error));
        }
    };

    return (
        <AdminPage
            title={t('partner_desk.report.title')}
            description={props.partner}
            activeKey="partner-orders"
            back={{
                href: props.backUrl,
                label: t('partner_desk.order', { number: props.number }),
            }}
        >
            {errors.form || errors.upload_id ? (
                <Alert
                    tone="warning"
                    title={errors.form ?? errors.upload_id}
                    announce
                />
            ) : null}
            <AdminCard
                title={t('partner_desk.report.whose')}
                description={t('partner_desk.report.compare')}
            >
                <p className="text-h1 wrap-anywhere text-text-primary">
                    {name}
                </p>
                <p className="text-h2 text-text-primary">
                    {t('partner_desk.age')}:{' '}
                    {patient.age === null
                        ? t('partner_desk.unknown')
                        : format.number(patient.age)}
                </p>
                <p className="text-h2 text-text-primary">
                    {t('partner_desk.order', { number: props.number })}
                </p>
                <p className="text-body text-text-secondary">{props.title}</p>
            </AdminCard>
            <AdminCard title={t('partner_desk.reports')}>
                {problem === null ? null : (
                    <Alert
                        tone="danger"
                        title={t('partner_desk.report.failed')}
                        announce
                    >
                        {problem}
                    </Alert>
                )}
                <Button
                    variant={picked === null ? 'primary' : 'secondary'}
                    className="self-start max-sm:self-stretch"
                    disabled={work !== null}
                    onClick={() => input.current?.click()}
                >
                    {picked === null
                        ? t('partner_desk.report.pick')
                        : t('partner_desk.report.pick_again')}
                </Button>
                <input
                    ref={input}
                    type="file"
                    hidden
                    multiple
                    accept={rules.accept.join(',')}
                    onChange={(event) => {
                        const files = [...(event.target.files ?? [])];
                        // Emptied, so that the same file can be picked again.
                        event.target.value = '';

                        if (files.length > 0) {
                            void pick(files);
                        }
                    }}
                />
                <p role="status" className="text-body text-text-secondary">
                    {work === null
                        ? ''
                        : work.doing === 'reading'
                          ? t('partner_desk.report.reading', {
                                page: work.page,
                            })
                          : t('partner_desk.report.sending', {
                                page: work.page,
                                pages: picked?.pages.length ?? work.page,
                            })}
                </p>
                {picked === null ? null : (
                    <>
                        <ol className="grid gap-4 sm:grid-cols-2">
                            {picked.pages.map((page, index) => (
                                <li key={index}>
                                    <PageOfReport
                                        picture={page}
                                        label={t('partner_desk.report.page', {
                                            page: index + 1,
                                        })}
                                    />
                                </li>
                            ))}
                        </ol>
                        <Checkbox
                            label={t('partner_desk.report.sure', {
                                name,
                                number: props.number,
                            })}
                            checked={isSure}
                            disabled={work !== null}
                            onCheckedChange={(checked) =>
                                setIsSure(checked === true)
                            }
                        />
                        <Button
                            className="self-start max-sm:self-stretch"
                            disabled={!isSure}
                            loading={work !== null}
                            onClick={() => void send()}
                        >
                            {t('partner_desk.report.send')}
                        </Button>
                    </>
                )}
            </AdminCard>
        </AdminPage>
    );
}

/** One page as the server will get it. The memory behind the picture goes with it. */
function PageOfReport({ picture, label }: { picture: Blob; label: string }) {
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
            alt={label}
            className="h-auto w-full rounded-lg border border-border-default"
        />
    );
}
