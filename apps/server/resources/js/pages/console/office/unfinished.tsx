// A supervisor ends a consult for a doctor who does not finish it (plan-WP-17 decision 24). Nobody signs for another doctor: the patient
// gets money back and may book anew. The page names the doctor and the hour, and no patient.
import { Head, router } from '@inertiajs/react';
import { CircleCheck } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { StepUpDialog } from '@/kit/auth/step-up-dialog';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import { useOnce } from '@/kit/rx/use-once';
import type { WorkUnfinishedPage } from '@/types/work-pages';

export default function Unfinished({
    rows,
    reasonMinChars,
    ownStepUp,
}: WorkUnfinishedPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, busy } = useOnce();
    const [closing, setClosing] = useState<
        WorkUnfinishedPage['rows'][number] | null
    >(null);
    const [error, setError] = useState<string | null>(null);
    // Kept over the second step, so that it is typed once.
    const [waiting, setWaiting] = useState<string | null>(null);
    const [isDone, setDone] = useState(false);
    const nameOf = (row: { doctorName: string | null }) =>
        row.doctorName ?? t('work_office.a_doctor');

    const close = async (reason: string) => {
        if (closing === null) {
            return;
        }
        setError(null);
        const answer = await run(closing.closeUrl, { reason });

        if (answer?.is === 'done') {
            setClosing(null);
            setDone(true);
            router.reload({ only: ['rows'] });
        } else if (answer?.is === 'unknown') {
            setError(t('work_office.unknown'));
        } else if (answer?.is === 'refused') {
            if (
                answer.failure.code === 'step_up_required' &&
                ownStepUp !== null
            ) {
                setWaiting(reason);
            } else {
                setError(answer.failure.message ?? t('work_office.unknown'));
            }
        }
    };

    return (
        <AuthWorkArea
            surface="console"
            title={t('work_office.title')}
            activeKey="unfinished"
        >
            <Head title={t('work_office.title')} />
            <div className="mx-auto flex w-full max-w-[900px] min-w-0 flex-col gap-6">
                {isDone ? (
                    <Alert
                        tone="success"
                        announce
                        title={t('work_office.done')}
                    />
                ) : null}
                {rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={CircleCheck}
                        title={t('work_office.none.title')}
                        message={t('work_office.none.message')}
                    />
                ) : (
                    <AdminCard
                        title={t('work_office.list')}
                        description={t('work_office.hint')}
                    >
                        <ul className="flex flex-col divide-y divide-border-default">
                            {rows.map((row) => (
                                <li
                                    key={row.closeUrl}
                                    className="flex flex-wrap items-center justify-between gap-3 py-4"
                                >
                                    <div className="min-w-0">
                                        <p className="text-body-strong wrap-anywhere text-text-primary">
                                            {nameOf(row)}
                                        </p>
                                        <p className="text-label text-text-secondary">
                                            {t('work_office.ended', {
                                                time: format.dateTime(
                                                    row.endedAt,
                                                ),
                                            })}
                                        </p>
                                    </div>
                                    <Button
                                        variant="secondary"
                                        aria-label={t('work_office.close_one', {
                                            name: nameOf(row),
                                            time: format.dateTime(row.endedAt),
                                        })}
                                        onClick={() => {
                                            setDone(false);
                                            setClosing(row);
                                        }}
                                    >
                                        {t('work_office.close')}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </AdminCard>
                )}
            </div>
            <ConfirmDialog
                open={closing !== null && waiting === null}
                onOpenChange={() => {
                    setClosing(null);
                    setError(null);
                }}
                tone="danger"
                title={t('work_office.ask', {
                    name: closing === null ? '' : nameOf(closing),
                })}
                description={t('work_office.text')}
                confirmLabel={t('work_office.close')}
                busy={busy}
                reasonRequired={{ minLength: reasonMinChars, maxLength: 500 }}
                onConfirm={(reason) => void close(reason ?? '')}
            >
                {error === null ? null : (
                    <Alert tone="danger" announce title={error} />
                )}
            </ConfirmDialog>
            {ownStepUp === null ? null : (
                <StepUpDialog
                    open={waiting !== null}
                    onOpenChange={(next) => {
                        if (!next) {
                            setWaiting(null);
                        }
                    }}
                    method={ownStepUp.method}
                    stepUpUrl={ownStepUp.url}
                    stepUpMinutes={ownStepUp.minutes}
                    onConfirmed={() => {
                        const reason = waiting ?? '';
                        setWaiting(null);
                        void close(reason);
                    }}
                />
            )}
        </AuthWorkArea>
    );
}
