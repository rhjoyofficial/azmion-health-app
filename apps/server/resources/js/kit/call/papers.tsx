// The papers beside a call (plan-WP-16 decision 19). A photo is made small on the phone, a PDF becomes one picture a page, as in the
// record of the patient. A picture is fetched only when somebody opens it: each opening stands in the access log.
import { FileText } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { Dialog } from '@/kit/feedback/dialog';
import { FilePicker } from '@/kit/forms/file-picker';
import { FormField } from '@/kit/forms/form-field';
import { useI18n } from '@/kit/i18n/i18n';
import type { Translate } from '@/kit/i18n/i18n';
import { PdfPagesRefused } from '@/lib/pdf-pages';
import {
    PhotoRefused,
    isPdf,
    preparePdf,
    preparePhoto,
} from '@/pages/patient/vault/parts/prepare';
import type { CallPaper, CallPapers as Papers } from '@/types/calls-pages';
import type { UploadRules } from '@/types/vault-pages';
import { POLL, useAskAgain } from './beside';

/**
 * The smallest page the office can ask for (UploadLimits): what fits here fits always, and less goes over the line of the call. Ten
 * pages: one login may send 30 pictures an hour (`rate_limits.upload`).
 */
const RULES: UploadRules = {
    accept: ['image/jpeg', 'image/png', 'application/pdf'],
    originalMb: 20,
    targetBytes: 500 * 1024,
    minEdgePx: 900,
    maxPages: 10,
    pdfOriginalMb: 0,
};

type Reading = {
    papers: CallPaper[];
    isOpen: boolean;
    isFailed: boolean | null;
};
type Sending = { done: number; all: number };
type Problem = { words: string; rest: Blob[]; done: number };

export function CallPapers({ url, news }: { url: string; news: number }) {
    const { t } = useI18n();
    const [reading, setReading] = useState<Reading>({
        papers: [],
        isOpen: false,
        isFailed: null,
    });
    const [opened, setOpened] = useState<CallPaper | null>(null);

    const ask = useCallback(async () => {
        const answer = await requestJson<Papers>(url, {
            method: 'GET',
            headers: POLL,
        });
        setReading((old) =>
            answer.ok
                ? { ...answer.data, isFailed: false }
                : { ...old, isFailed: true },
        );
    }, [url]);
    const askNow = useAskAgain(ask, news);

    return (
        <section
            aria-label={t('call.papers.title')}
            className="flex min-w-0 flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-4"
        >
            <h2 className="text-h3 text-text-primary">
                {t('call.papers.title')}
            </h2>
            {reading.isFailed === true ? (
                <Alert tone="warning" title={t('call.papers.not_loaded')} />
            ) : null}
            {reading.papers.length > 0 ? (
                <ul className="flex min-w-0 flex-col gap-2">
                    {reading.papers.map((paper) => (
                        <Row
                            key={paper.id}
                            paper={paper}
                            onOpen={() => setOpened(paper)}
                        />
                    ))}
                </ul>
            ) : reading.isFailed === false ? (
                <p className="text-body text-text-secondary">
                    {t('call.papers.empty')}
                </p>
            ) : null}
            {reading.isOpen ? <Send url={url} onSent={askNow} /> : null}
            <Opened paper={opened} onClose={() => setOpened(null)} />
        </section>
    );
}

function Row({ paper, onOpen }: { paper: CallPaper; onOpen: () => void }) {
    const { t } = useI18n();

    return (
        <li className="flex min-w-0 flex-wrap items-center justify-between gap-2 rounded-md bg-surface-sunken px-3 py-2">
            <span className="flex min-w-0 flex-col">
                <span className="text-body break-words text-text-primary">
                    {paper.title}
                </span>
                <span className="flex flex-wrap gap-x-2 text-caption-regular text-text-secondary">
                    <span className="min-w-0 break-words">
                        {paper.name ?? t('call.chat.somebody')}
                    </span>
                    <DateText value={paper.sentAt} mode="time" />
                </span>
            </span>
            {paper.url === null ? null : (
                <Button
                    variant="secondary"
                    aria-label={t('call.papers.open_one', {
                        title: paper.title,
                    })}
                    onClick={onOpen}
                >
                    {t('call.papers.open')}
                </Button>
            )}
        </li>
    );
}

function Opened({
    paper,
    onClose,
}: {
    paper: CallPaper | null;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const [failed, setFailed] = useState<string | null>(null);

    return (
        <Dialog
            open={paper !== null}
            onOpenChange={() => {
                setFailed(null);
                onClose();
            }}
            title={paper?.title ?? ''}
            icon={FileText}
            closeLabel={t('call.papers.close')}
        >
            {paper === null ? null : failed === paper.id ? (
                <p role="alert" className="text-body text-text-primary">
                    {t('call.papers.not_opened')}
                </p>
            ) : (
                <img
                    src={paper.url ?? undefined}
                    alt={paper.title}
                    onError={() => setFailed(paper.id)}
                    className="h-auto w-full rounded-md bg-white"
                />
            )}
        </Dialog>
    );
}

function Send({ url, onSent }: { url: string; onSent: () => Promise<void> }) {
    const { t } = useI18n();
    const [sending, setSending] = useState<Sending | null>(null);
    const [problem, setProblem] = useState<Problem | null>(null);
    const [round, setRound] = useState(0);
    const stop = useRef<AbortController | null>(null);

    useEffect(() => () => stop.current?.abort(), []);

    /** One after the other: the server takes one picture of a login at a time. */
    const send = async (pages: Blob[], done: number) => {
        const all = done + pages.length;
        setProblem(null);

        for (const [index, picture] of pages.entries()) {
            setSending({ done: done + index, all });
            const body = new FormData();
            // Never the name of the file: it can say what the paper is about.
            body.append('file', picture, 'paper.jpg');
            const answer = await requestJson<CallPaper>(url, {
                body,
                signal: stop.current?.signal,
            });

            if (stop.current?.signal.aborted) {
                return;
            }

            if (!answer.ok) {
                // The server looked at this picture and does not take it: the same one again would change nothing.
                const isFinal = answer.status === 422;
                setProblem({
                    words:
                        answer.errors.file ??
                        answer.message ??
                        t('call.papers.not_sent'),
                    rest: isFinal ? [] : pages.slice(index),
                    done: done + index,
                });
                break;
            }
        }
        setSending(null);
        await onSent();
    };

    const take = async (file: File) => {
        stop.current?.abort();
        stop.current = new AbortController();
        const { signal } = stop.current;
        setProblem(null);
        setSending({ done: 0, all: 0 });

        let pages: Blob[];

        try {
            pages = isPdf(file)
                ? await preparePdf(file, RULES, signal, () => undefined)
                : [await preparePhoto(file, RULES)];
        } catch (error) {
            if (!signal.aborted) {
                setSending(null);
                setProblem({ words: wordsOf(error, t), rest: [], done: 0 });
            }

            return;
        }

        if (!signal.aborted) {
            await send(pages, 0);
        }
    };

    return (
        <div className="flex min-w-0 flex-col gap-2">
            <FormField
                label={t('call.papers.field')}
                hint={t('call.papers.hint')}
                error={problem?.words}
            >
                {(control) => (
                    <FilePicker
                        {...control}
                        key={round}
                        accept={RULES.accept.join(',')}
                        disabled={sending !== null}
                        onChange={({ target }) => {
                            const file = target.files?.[0];

                            if (file) {
                                void take(file).finally(() =>
                                    setRound((now) => now + 1),
                                );
                            }
                        }}
                    />
                )}
            </FormField>
            <p
                role="status"
                className="text-body text-text-secondary empty:hidden"
            >
                {sending === null
                    ? null
                    : sending.all === 0
                      ? t('call.papers.preparing')
                      : t('call.papers.sending', {
                            number: sending.done + 1,
                            all: sending.all,
                        })}
            </p>
            {problem !== null && problem.rest.length > 0 && sending === null ? (
                <div className="flex flex-wrap items-center gap-3">
                    <span className="text-body text-text-primary">
                        {t('call.papers.rest', { number: problem.rest.length })}
                    </span>
                    <Button
                        variant="secondary"
                        onClick={() => void send(problem.rest, problem.done)}
                    >
                        {t('call.papers.again')}
                    </Button>
                </div>
            ) : null}
        </div>
    );
}

function wordsOf(error: unknown, t: Translate): string {
    if (error instanceof PhotoRefused) {
        return t(`vault_pages.photo.${error.reason}`, error.values);
    }

    return error instanceof PdfPagesRefused
        ? t(`vault_pages.pdf.${error.reason}`, error.values)
        : t('vault_pages.photo.unreadable');
}
