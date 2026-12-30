// One report after a consult for the patient's side (plan-WP-17 decision 39): what was sent, and the answer of the doctor.
import { Head, Link } from '@inertiajs/react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { ReportNotes, ReportPapers } from '@/kit/rx/report-view';
import type { RxReportPage } from '@/types/prescriptions-report';

export default function ReportOfPatient({
    barName,
    person,
    report,
    moreUrl,
    bookUrl,
    listUrl,
}: RxReportPage) {
    const { t } = useI18n();
    const format = useFormat();
    const title = t('rx_report.page');

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="prescriptions"
            actingFor={
                barName === null ? null : <ActingForPersonBar name={barName} />
            }
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <p className="text-body text-text-secondary">
                    {t('rx_report.sent_on', {
                        date: format.dateTime(report.sentAt),
                    })}
                </p>
                {report.answeredAt === null ? (
                    <Alert
                        tone="info"
                        title={t('rx_report.waiting', {
                            date: format.dateTime(report.dueAt),
                        })}
                    >
                        {t('rx_report.urgent', { person: person.name })}
                    </Alert>
                ) : (
                    <AccountCard title={t('rx_report.answer')}>
                        {report.answer === null ? null : (
                            <>
                                <p className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                                    {report.answer.text}
                                </p>
                                <p className="text-body text-text-secondary">
                                    {t('rx_report.signed', {
                                        doctor: report.answer.doctor,
                                        number: report.answer.number,
                                    })}
                                </p>
                            </>
                        )}
                        {report.offersVisit ? (
                            <>
                                <p className="text-body-strong text-text-primary">
                                    {t('rx_report.visit', {
                                        person: person.name,
                                    })}
                                </p>
                                <Button asChild className={wrapButton}>
                                    <Link href={bookUrl}>
                                        {t('rx_report.book')}
                                    </Link>
                                </Button>
                            </>
                        ) : null}
                    </AccountCard>
                )}
                <AccountCard title={t('rx_report.sent_papers')}>
                    <ReportPapers papers={report.papers} />
                    {moreUrl === null ? null : (
                        <Button
                            asChild
                            variant="secondary"
                            className={wrapButton}
                        >
                            <Link href={moreUrl}>{t('rx_report.more')}</Link>
                        </Button>
                    )}
                </AccountCard>
                {report.notes.length === 0 ? null : (
                    <AccountCard title={t('rx_report.sent_note')}>
                        <ReportNotes notes={report.notes} />
                    </AccountCard>
                )}
                <Button
                    asChild
                    variant="secondary"
                    className={`self-start ${wrapButton}`}
                >
                    <Link href={listUrl}>{t('rx_report.back')}</Link>
                </Button>
            </div>
        </AuthWorkArea>
    );
}
