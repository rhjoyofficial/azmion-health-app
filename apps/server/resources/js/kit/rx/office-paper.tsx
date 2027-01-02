// A signed prescription for the office (plan-WP-17 decision 20), in the admin area and on the console: nothing before a written reason. The
// words are in no prop of the page and nowhere but in this window's memory: leaving the page forgets them. The medical lead can cancel here
// (decision 26); a supervisor gets no address for it.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { StepUpDialog } from '@/kit/auth/step-up-dialog';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, useAdminStepUp } from '@/kit/layouts/admin-page';
import { PrivateWarnings } from '@/kit/rx/private-warnings';
import { useOnce } from '@/kit/rx/use-once';
import { WordsView } from '@/kit/rx/words-view';
import type {
    RxOfficeAnswer,
    RxOfficePageProps,
    RxOfficeVersion,
} from '@/types/prescriptions-pages';

const TONE = {
    signed: 'success',
    superseded: 'neutral',
    cancelled: 'danger',
} as const;

function RecordView({ record }: { record: RxOfficeVersion['record'] }) {
    const { t } = useI18n();
    const { allergies, pregnancy, weight } = record.facts;
    const word = (part: string, answer: string | null) =>
        answer === null
            ? t('rx_office.record.not_asked')
            : t(`rx_page.facts.${part}${answer}`);
    const facts = [
        [
            t('rx_office.record.allergies'),
            [word('allergies_', allergies.answer), ...allergies.said].join(
                ', ',
            ),
        ],
        [t('rx_office.record.pregnancy'), word('', pregnancy)],
        [
            t('rx_office.record.weight'),
            weight.kg === null
                ? t('rx_page.facts.weight_not_known')
                : `${weight.kg} kg`,
        ],
    ];

    return (
        <section className="flex flex-col gap-3 rounded-md bg-surface-sunken p-4">
            <h3 className="text-h4">{t('rx_office.record.title')}</h3>
            <p className="text-small text-text-secondary">
                {t('rx_office.record.hint')}
            </p>
            <dl className="grid gap-3 sm:grid-cols-3">
                {facts.map(([label, value]) => (
                    <div key={label}>
                        <dt className="text-label text-text-secondary">
                            {label}
                        </dt>
                        <dd className="whitespace-pre-wrap">{value}</dd>
                    </div>
                ))}
            </dl>
            {Object.values(record.answers).map((answer) => (
                <p key={answer} lang="en">
                    {answer}
                </p>
            ))}
            {record.warnings.length === 0 ? (
                <p>{t('rx_office.record.none')}</p>
            ) : (
                <ul className="flex list-disc flex-col gap-2 pl-5">
                    {record.warnings.map((warning) => (
                        <li key={`${warning.code}|${warning.line}`}>
                            {warning.line === null
                                ? null
                                : `${t('rx_office.record.line', { n: warning.line })}: `}
                            <span lang="en">{warning.text}</span>
                            {warning.reason === null ? null : (
                                <p className="whitespace-pre-wrap text-text-secondary">
                                    {t('rx_office.record.reason', {
                                        reason: warning.reason,
                                    })}
                                </p>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

export function OfficePaper({
    number,
    reasonMinChars,
    actions,
}: RxOfficePageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const stepUp = useAdminStepUp();
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [isLoading, setLoading] = useState(false);
    const [versions, setVersions] = useState<RxOfficeVersion[] | null>(null);

    const [isCancelling, setCancelling] = useState(false);
    const [cancelError, setCancelError] = useState<string | null>(null);
    const [cancelled, setCancelled] = useState(false);
    // Kept over the second step, so the medical lead types it once.
    const [waiting, setWaiting] = useState<string | null>(null);
    const { run, busy } = useOnce();

    const read = async () => {
        if (isLoading) {
            return;
        }

        setLoading(true);
        setError(null);
        const answer = await requestJson<RxOfficeAnswer>(actions.read, {
            body: { reason },
        });
        setLoading(false);

        if (answer.ok) {
            setVersions(answer.data.versions);
        } else {
            setError(
                answer.errors.reason ??
                    answer.message ??
                    t('rx_office.not_there'),
            );
        }
    };

    const cancel = async (why: string) => {
        if (actions.cancel === null) {
            return;
        }

        setCancelError(null);
        const result = await run(actions.cancel, { reason: why });

        if (result?.is === 'done') {
            setCancelling(false);
            setWaiting(null);
            setCancelled(true);
        } else if (result?.is === 'unknown') {
            setCancelError(t('rx_page.unknown_again'));
        } else if (result?.is === 'refused') {
            if (result.failure.code === 'step_up_required' && stepUp) {
                setWaiting(why);
            } else {
                setCancelError(
                    result.failure.message ?? t('rx_office.not_there'),
                );
            }
        }
    };

    return (
        <>
            {cancelled ? (
                <Alert
                    tone="success"
                    announce
                    title={t('rx_office.cancel.done')}
                />
            ) : null}
            {versions === null ? (
                <AdminCard title={t('rx_office.read.title')}>
                    <form
                        noValidate
                        className="flex flex-col gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            void read();
                        }}
                    >
                        <FormField
                            label={t('admin_common.reason.label')}
                            hint={t('admin_common.reason.hint')}
                            error={error ?? undefined}
                            required
                        >
                            {(control) => (
                                <Textarea
                                    {...control}
                                    rows={3}
                                    maxLength={500}
                                    value={reason}
                                    onChange={(event) =>
                                        setReason(event.target.value)
                                    }
                                />
                            )}
                        </FormField>
                        <Button
                            type="submit"
                            className="self-start"
                            loading={isLoading}
                        >
                            {t('rx_office.read.send')}
                        </Button>
                    </form>
                </AdminCard>
            ) : (
                versions.map((version) => (
                    <AdminCard
                        key={version.words.version}
                        title={t('rx_office.version', {
                            n: version.words.version,
                            time: format.dateTime(version.signedAt),
                        })}
                    >
                        <div className="flex flex-col gap-4">
                            <Badge
                                tone={TONE[version.status]}
                                className="self-start"
                            >
                                {t(`rx_office.status.${version.status}`)}
                            </Badge>
                            {version.changeReason === null ? null : (
                                <p className="whitespace-pre-wrap">
                                    {t('rx_office.change_reason', {
                                        reason: version.changeReason,
                                    })}
                                </p>
                            )}
                            {version.cancelledAt === null ? null : (
                                <p className="whitespace-pre-wrap">
                                    {t('rx_office.cancel_reason', {
                                        time: format.dateTime(
                                            version.cancelledAt,
                                        ),
                                        reason: version.cancelReason ?? '',
                                    })}
                                </p>
                            )}
                            <WordsView words={version.words} />
                            <RecordView record={version.record} />
                        </div>
                    </AdminCard>
                ))
            )}
            {versions === null || actions.privateWarnings === null ? null : (
                <AdminCard title={t('rx_office.private.title')}>
                    <PrivateWarnings
                        url={actions.privateWarnings}
                        needsReason
                    />
                </AdminCard>
            )}
            {actions.cancel === null || cancelled ? null : (
                <Button
                    variant="danger"
                    className="self-start"
                    onClick={() => setCancelling(true)}
                >
                    {t('rx_office.cancel.button')}
                </Button>
            )}
            <ConfirmDialog
                open={isCancelling && waiting === null}
                onOpenChange={(next) => {
                    setCancelling(next);
                    setCancelError(null);
                }}
                tone="danger"
                title={t('rx_office.cancel.title', { number })}
                description={t('rx_office.cancel.hint')}
                confirmLabel={t('rx_office.cancel.confirm')}
                busy={busy}
                reasonRequired={{ minLength: reasonMinChars, maxLength: 500 }}
                onConfirm={(why) => void cancel(why ?? '')}
            >
                {cancelError === null ? null : (
                    <Alert tone="danger" announce title={cancelError} />
                )}
            </ConfirmDialog>
            {stepUp ? (
                <StepUpDialog
                    open={waiting !== null}
                    onOpenChange={(next) => {
                        if (!next) {
                            setWaiting(null);
                        }
                    }}
                    method={stepUp.method}
                    stepUpUrl={stepUp.url}
                    stepUpMinutes={stepUp.minutes}
                    onConfirmed={() => {
                        const why = waiting ?? '';
                        setWaiting(null);
                        void cancel(why);
                    }}
                />
            ) : null}
        </>
    );
}
