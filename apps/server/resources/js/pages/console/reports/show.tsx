// One report after a consult for the doctor it was sent to (plan-WP-17 decision 39): the papers, the note, and one answer that stays.
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Alert } from '@/kit/feedback/alert';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { ReportNotes, ReportPapers } from '@/kit/rx/report-view';
import { useOnce } from '@/kit/rx/use-once';
import type { RxReportAnswerPage } from '@/types/prescriptions-report';

export default function ReportForDoctor({
    patient,
    report,
    textMax,
    answerUrl,
    consultUrl,
    listUrl,
}: RxReportAnswerPage) {
    const { t } = useI18n();
    const format = useFormat();
    // The tab has one fixed word; the name stands only on the page.
    const title = t('rx_report.desk.title');

    return (
        <AuthWorkArea surface="console" title={title} activeKey="reports">
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-[900px] flex-col gap-6">
                <header className="flex flex-col gap-1">
                    <h2 className="text-h2 wrap-anywhere text-text-primary">
                        {t('rx_report.desk.about', { person: patient.name })}
                    </h2>
                    <p className="text-body text-text-secondary">
                        {t('rx_report.sent_on', {
                            date: format.dateTime(report.sentAt),
                        })}
                    </p>
                </header>
                <section className="flex flex-col gap-3">
                    <h3 className="text-h3 text-text-primary">
                        {t('rx_report.sent_papers')}
                    </h3>
                    <ReportPapers papers={report.papers} />
                </section>
                {report.notes.length === 0 ? null : (
                    <section className="flex flex-col gap-3">
                        <h3 className="text-h3 text-text-primary">
                            {t('rx_report.desk.note')}
                        </h3>
                        <ReportNotes notes={report.notes} />
                    </section>
                )}
                {answerUrl === null ? (
                    <Alert
                        tone="success"
                        title={t('rx_report.desk.answered', {
                            date:
                                report.answeredAt === null
                                    ? ''
                                    : format.dateTime(report.answeredAt),
                        })}
                    >
                        {report.answer === null ? null : (
                            <p className="wrap-anywhere whitespace-pre-line">
                                {report.answer.text}
                            </p>
                        )}
                        {report.offersVisit ? (
                            <p>{t('rx_report.desk.visit_offered')}</p>
                        ) : null}
                    </Alert>
                ) : (
                    <AnswerForm
                        url={answerUrl}
                        dueAt={report.dueAt}
                        textMax={textMax}
                    />
                )}
                <div className="flex flex-wrap gap-3">
                    <Button asChild variant="secondary">
                        <Link href={consultUrl}>
                            {t('rx_report.desk.consult')}
                        </Link>
                    </Button>
                    <Button asChild variant="secondary">
                        <Link href={listUrl}>{title}</Link>
                    </Button>
                </div>
            </div>
        </AuthWorkArea>
    );
}

function AnswerForm({
    url,
    dueAt,
    textMax,
}: {
    url: string;
    dueAt: string;
    textMax: number;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, busy } = useOnce();
    const [text, setText] = useState('');
    const [offersVisit, setOffersVisit] = useState(false);
    const [missing, setMissing] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);

    const send = async () => {
        if (text.trim() === '' && !offersVisit) {
            setMissing(true);

            return;
        }

        setProblem(null);
        const answer = await run(url, {
            text: text.trim() === '' ? null : text,
            offersVisit,
        });

        if (answer?.is === 'done') {
            router.reload();
        } else if (answer?.is === 'unknown') {
            setProblem(t('rx_report.desk.unknown'));
        } else if (answer?.is === 'refused') {
            setProblem(answer.failure.message ?? t('rx_report.desk.failed'));
        }
    };

    return (
        <form
            noValidate
            className="flex flex-col items-start gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                void send();
            }}
        >
            <p className="text-body-strong text-text-primary">
                {t('rx_report.desk.due', { date: format.dateTime(dueAt) })}
            </p>
            <FormField
                label={t('rx_report.desk.text')}
                hint={t('rx_report.desk.text_hint')}
                error={missing ? t('rx_report.desk.text_missing') : undefined}
                className="w-full"
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={6}
                        maxLength={textMax}
                        value={text}
                        onChange={(event) => {
                            setMissing(false);
                            setText(event.target.value);
                        }}
                    />
                )}
            </FormField>
            <Checkbox
                label={t('rx_report.desk.visit')}
                hint={t('rx_report.desk.visit_hint')}
                checked={offersVisit}
                onCheckedChange={(next) => {
                    setMissing(false);
                    setOffersVisit(next === true);
                }}
            />
            {problem === null ? null : (
                <Alert tone="danger" announce title={problem} />
            )}
            <Button type="submit" loading={busy}>
                {t('rx_report.desk.send')}
            </Button>
        </form>
    );
}
