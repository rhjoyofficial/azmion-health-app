// DC-03, the own application while it waits or is decided (plan-WP-11 decisions 7, 11, 14). It says
// what a reviewer wrote TO the doctor and nothing else of a review: not who, not that a first of two
// answers is there, not why somebody was suspended.
import { Head, Link, usePage } from '@inertiajs/react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { OwnCredentials } from '@/kit/doctors/own-credentials';
import { OwnCard } from '@/kit/doctors/own-parts';
import { Timeline, TimelineItem } from '@/kit/display/timeline';
import { Alert } from '@/kit/feedback/alert';
import type { AlertTone } from '@/kit/feedback/alert';
import { formatDate, formatDateTime } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { ApplicationStatusPageProps } from '@/types/doctors-pages';

const tones: Record<ApplicationStatusPageProps['status'], AlertTone> = {
    applied: 'info',
    under_review: 'info',
    approved: 'success',
    rejected: 'danger',
    suspended: 'warning',
    left: 'info',
};

export default function ApplicationStatus({
    status,
    submittedAt,
    decidedAt,
    rejectedReason,
    reapplyFrom,
    credentials,
    actions,
}: ApplicationStatusPageProps) {
    const { t, digits, grouping } = useI18n();
    const format = { digits, grouping };
    // A form of an old tab ends here when the application was sent meanwhile (ClosedApplication).
    const closed = usePage().props.errors?.form;
    const waits = status === 'applied' || status === 'under_review';

    return (
        <AuthWorkArea
            surface="console"
            title={t('doctors.application.title')}
            activeKey="application"
        >
            <Head title={t('doctors.application.title')} />
            <div className="flex flex-col gap-5">
                {closed === undefined ? null : (
                    <Alert
                        tone="danger"
                        title={closed}
                        announce
                        className="max-w-2xl"
                    />
                )}
                <Alert
                    tone={tones[status]}
                    title={t(`doctors.status.${status}.title`)}
                    className="max-w-2xl"
                >
                    <p>{t(`doctors.status.${status}.text`)}</p>
                    {rejectedReason ? (
                        <p className="mt-2 whitespace-pre-line">
                            <strong className="text-body-strong">
                                {t('doctors.status.reason')}
                            </strong>{' '}
                            {rejectedReason}
                        </p>
                    ) : null}
                    {reapplyFrom ? (
                        <p className="mt-2">
                            {t('doctors.status.reapply_from', {
                                time: formatDateTime(reapplyFrom, format),
                            })}
                        </p>
                    ) : null}
                </Alert>
                {actions.start || actions.feeOffers ? (
                    <div className="flex flex-wrap gap-3">
                        {actions.start ? (
                            <Button asChild>
                                <Link href={actions.start}>
                                    {t('doctors.status.start')}
                                </Link>
                            </Button>
                        ) : null}
                        {actions.feeOffers ? (
                            <Button asChild variant="secondary">
                                <Link href={actions.feeOffers}>
                                    {t('doctors.send.fee_link')}
                                </Link>
                            </Button>
                        ) : null}
                    </div>
                ) : null}
                <OwnCard title={t('doctors.status.steps')}>
                    <Timeline label={t('doctors.status.steps')}>
                        <TimelineItem
                            state="done"
                            title={t('doctors.status.step_sent')}
                            meta={
                                submittedAt
                                    ? formatDate(submittedAt, format)
                                    : undefined
                            }
                        />
                        <TimelineItem
                            state={waits ? 'current' : 'done'}
                            title={t('doctors.status.step_review')}
                        />
                        <TimelineItem
                            state={waits ? 'upcoming' : 'done'}
                            title={t(
                                waits
                                    ? 'doctors.status.step_answer'
                                    : status === 'rejected'
                                      ? 'doctors.status.step_rejected'
                                      : 'doctors.status.step_approved',
                            )}
                            meta={
                                decidedAt
                                    ? formatDate(decidedAt, format)
                                    : undefined
                            }
                            last
                        />
                    </Timeline>
                </OwnCard>
                <OwnCard title={t('doctors.status.documents')}>
                    <OwnCredentials
                        credentials={credentials}
                        isOver={status === 'rejected' || status === 'left'}
                    />
                </OwnCard>
            </div>
        </AuthWorkArea>
    );
}
