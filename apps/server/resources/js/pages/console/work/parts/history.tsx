// The part "patient" of the workspace (plan-WP-19 decisions 6 to 8): fetched when the page opens, because the server writes every opening
// into the access log. HEALTH DATA: it lives in the memory of this page only. A paper opens in a sheet beside the call, never in a tab.
import { useCallback, useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Answers, Recording } from '@/kit/booking/intake-answers';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type {
    WorkHistory,
    WorkList,
    WorkOldNote,
    WorkOldPrescription,
    WorkPaper,
} from '@/types/work-pages';
import { NoteWords } from './notes';
import { OpenedSheet } from './opened-sheet';
import type { Opened } from './opened-sheet';

export function HistoryPart({ url }: { url: string }) {
    const { t } = useI18n();
    const [history, setHistory] = useState<WorkHistory | null>(null);
    const [hasFailed, setFailed] = useState(false);
    const [opened, setOpened] = useState<Opened | null>(null);
    const isGone = useRef(false);

    const load = useCallback(async () => {
        const answer = await requestJson<WorkHistory>(url, { method: 'GET' });

        if (isGone.current) {
            return;
        }

        if (answer.ok) {
            setHistory(answer.data);
        } else {
            setFailed(true);
        }
    }, [url]);

    useEffect(() => {
        isGone.current = false;
        void load();

        return () => {
            isGone.current = true;
        };
    }, [load]);

    if (history === null) {
        return hasFailed ? (
            <StateBlock
                kind="error"
                title={t('work_page.patient.failed')}
                onRetry={() => {
                    setFailed(false);
                    void load();
                }}
            />
        ) : (
            <StateBlock kind="loading" title={t('work_page.patient.loading')} />
        );
    }

    const { profile, form, running } = history;

    return (
        <div className="flex min-w-0 flex-col gap-6">
            <AdminCard title={t('work_page.patient.profile')}>
                <Words
                    label={t('work_page.patient.allergies')}
                    none={t('work_page.patient.no_allergies')}
                    rows={profile.allergies.map((one) =>
                        [one.words, one.reaction].filter(Boolean).join(': '),
                    )}
                />
                <Words
                    label={t('work_page.patient.conditions')}
                    none={t('work_page.patient.no_conditions')}
                    rows={profile.conditions.map((one) => one.words)}
                />
                <Words
                    label={t('work_page.patient.running')}
                    none={t('work_page.patient.no_running')}
                    rows={running.map((one) => `${one.name} (${one.number})`)}
                />
            </AdminCard>
            <AdminCard title={t('work_page.patient.form')}>
                {form.questions.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('work_page.patient.no_form')}
                    </p>
                ) : (
                    <Answers
                        questions={form.questions}
                        answers={form.answers}
                    />
                )}
                {form.voice === null ? null : (
                    <Recording
                        voice={form.voice}
                        renew={async () => {
                            const answer = await requestJson<WorkHistory>(url, {
                                method: 'GET',
                            });

                            return answer.ok
                                ? (answer.data.form.voice?.url ?? null)
                                : null;
                        }}
                    />
                )}
            </AdminCard>
            <Rows<WorkOldPrescription>
                title={t('work_page.patient.prescriptions')}
                none={t('work_page.patient.no_prescriptions')}
                first={history.prescriptions}
                url={`${url}/prescriptions`}
                row={(one) => (
                    <>
                        <Line on={one.on} words={one.doctor} />
                        <p className="text-body-strong wrap-anywhere text-text-primary">
                            {one.diagnosis}
                        </p>
                        <p className="text-body wrap-anywhere text-text-primary">
                            {one.medicines.join(', ')}
                        </p>
                        <Button
                            variant="secondary"
                            size="sm"
                            className="self-start"
                            aria-label={t('work_page.patient.open_one', {
                                name: one.number,
                            })}
                            onClick={() =>
                                setOpened({
                                    is: 'prescription',
                                    title: one.number,
                                    url: `${url}/prescriptions/${one.id}`,
                                })
                            }
                        >
                            {t('work_page.patient.open')}
                        </Button>
                    </>
                )}
            />
            <Rows<WorkOldNote>
                title={t('work_page.patient.notes')}
                none={t('work_page.patient.no_notes')}
                first={history.notes}
                url={`${url}/notes`}
                row={(one) => (
                    <>
                        <Line on={one.on} words={one.doctor} />
                        <NoteWords note={one} />
                    </>
                )}
            />
            <Rows<WorkPaper>
                title={t('work_page.patient.papers')}
                none={t('work_page.patient.no_papers')}
                first={history.papers}
                url={`${url}/papers`}
                row={(one) => (
                    <>
                        <Line
                            on={one.on}
                            words={t(`console_vault.kind.${one.kind}`)}
                        />
                        <p className="text-body-strong wrap-anywhere text-text-primary">
                            {one.title}
                        </p>
                        <Button
                            variant="secondary"
                            size="sm"
                            className="self-start"
                            aria-label={t('work_page.patient.open_one', {
                                name: one.title,
                            })}
                            onClick={() =>
                                setOpened({
                                    is: 'paper',
                                    title: one.title,
                                    url: `${url}/papers/${one.id}`,
                                })
                            }
                        >
                            {t('work_page.patient.open')}
                        </Button>
                    </>
                )}
            />
            <OpenedSheet opened={opened} onClose={() => setOpened(null)} />
        </div>
    );
}

function Line({ on, words }: { on: string | null; words: string | null }) {
    return (
        <p className="text-label text-text-secondary">
            {on === null ? null : <DateText value={on} />}
            {on === null || words === null ? null : ', '}
            {words}
        </p>
    );
}

function Words({
    label,
    none,
    rows,
}: {
    label: string;
    none: string;
    rows: string[];
}) {
    return (
        <div className="flex flex-col gap-1">
            <h3 className="text-label text-text-secondary">{label}</h3>
            {rows.length === 0 ? (
                <p className="text-body text-text-secondary">{none}</p>
            ) : (
                <ul className="list-disc pl-5 text-body wrap-anywhere text-text-primary">
                    {rows.map((words, at) => (
                        <li key={`${at}-${words}`}>{words}</li>
                    ))}
                </ul>
            )}
        </div>
    );
}

/** One list with "show more"; each further page is a reading of its own at the server. */
function Rows<T extends { id: string }>({
    title,
    none,
    first,
    url,
    row,
}: {
    title: string;
    none: string;
    first: WorkList<T>;
    url: string;
    row: (one: T) => ReactNode;
}) {
    const { t } = useI18n();
    const [list, setList] = useState(first);
    const [isLoading, setLoading] = useState(false);
    const [hasFailed, setFailed] = useState(false);

    const more = async (cursor: string) => {
        setFailed(false);
        setLoading(true);
        const answer = await requestJson<WorkList<T>>(
            `${url}?cursor=${encodeURIComponent(cursor)}`,
            { method: 'GET' },
        );
        setLoading(false);

        if (answer.ok) {
            setList((now) => ({
                data: [...now.data, ...answer.data.data],
                nextCursor: answer.data.nextCursor,
            }));
        } else {
            setFailed(true);
        }
    };

    return (
        <AdminCard title={title}>
            {list.data.length === 0 ? (
                <p className="text-body text-text-secondary">{none}</p>
            ) : (
                <ul className="flex flex-col gap-4">
                    {list.data.map((one) => (
                        <li
                            key={one.id}
                            className="flex min-w-0 flex-col gap-2 border-b border-border-default pb-4 last:border-b-0 last:pb-0"
                        >
                            {row(one)}
                        </li>
                    ))}
                </ul>
            )}
            {hasFailed ? (
                <Alert
                    tone="danger"
                    announce
                    title={t('work_page.patient.more_failed')}
                />
            ) : null}
            {list.nextCursor === null ? null : (
                <Button
                    variant="ghost"
                    className="self-start"
                    loading={isLoading}
                    onClick={() => void more(list.nextCursor ?? '')}
                >
                    {t('work_page.patient.more')}
                </Button>
            )}
        </AdminCard>
    );
}
