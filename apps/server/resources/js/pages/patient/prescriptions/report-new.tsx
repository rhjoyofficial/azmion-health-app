// Showing a report to the doctor of a consult (plan-WP-17 decision 39): papers of the record and a note, free, until the window ends.
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { Checkbox } from '@/kit/forms/checkbox';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { useOnce } from '@/kit/rx/use-once';
import type {
    RxReportChoice,
    RxReportNewPage,
} from '@/types/prescriptions-report';

const ALLOWED = { filters: [], sorts: [] };

export default function ReportNew(props: RxReportNewPage) {
    const { t } = useI18n();
    const title = t('rx_report.title');

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="prescriptions"
            actingFor={
                props.barName === null ? null : (
                    <ActingForPersonBar name={props.barName} />
                )
            }
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                {props.until === null ? (
                    <StateBlock
                        kind="empty"
                        title={t('rx_report.over')}
                        message={t('rx_report.over_hint')}
                        action={
                            <Button asChild className={wrapButton}>
                                <Link href={props.bookUrl}>
                                    {t('rx_report.book')}
                                </Link>
                            </Button>
                        }
                    />
                ) : (
                    <SendForm {...props} until={props.until} />
                )}
            </div>
        </AuthWorkArea>
    );
}

function SendForm(props: RxReportNewPage & { until: string }) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, busy } = useOnce();
    const list = useCursorList<RxReportChoice>('papers', props.papers, ALLOWED);
    const [chosen, setChosen] = useState<string[]>([]);
    const [note, setNote] = useState('');
    const [missing, setMissing] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const until = format.dateTime(props.until);

    const send = async () => {
        if (chosen.length === 0) {
            setMissing(true);

            return;
        }

        setProblem(null);
        const answer = await run<{ url: string }>(props.sendUrl, {
            papers: chosen,
            note: note.trim() === '' ? null : note,
        });

        if (answer?.is === 'done') {
            router.visit(answer.data.url);
        } else if (answer?.is === 'unknown') {
            setProblem(t('rx_report.unknown'));
        } else if (answer?.is === 'refused') {
            setProblem(answer.failure.message ?? t('rx_report.failed'));
        }
    };

    return (
        <form
            noValidate
            className="flex flex-col gap-6"
            onSubmit={(event) => {
                event.preventDefault();
                void send();
            }}
        >
            <div className="flex flex-col gap-2 text-body text-text-primary">
                <p>{t('rx_report.intro', { person: props.person.name })}</p>
                <p>
                    {t('rx_report.until', { date: until })}{' '}
                    {t('rx_report.answer_in', {
                        n: format.number(props.answerHours),
                    })}
                </p>
                <p className="text-body-strong">
                    {t('rx_report.urgent', { person: props.person.name })}
                </p>
            </div>
            {props.sentUrl === null ? null : (
                <Alert tone="info" title={t('rx_report.sent_before')}>
                    <Link
                        href={props.sentUrl}
                        className="text-text-link underline"
                    >
                        {t('rx_report.open_sent')}
                    </Link>
                </Alert>
            )}
            <AccountCard
                title={t('rx_report.papers')}
                description={t('rx_report.papers_max', {
                    n: format.number(props.maxPapers),
                })}
            >
                {list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        title={t('rx_report.papers_none')}
                        message={t('rx_report.papers_none_hint')}
                    />
                ) : (
                    <ul
                        aria-label={t('rx_report.papers')}
                        className="flex flex-col gap-3"
                    >
                        {list.rows.map((paper) => {
                            const ticked = chosen.includes(paper.id);

                            return (
                                <li key={paper.id} className="min-w-0">
                                    <Checkbox
                                        label={
                                            <span className="wrap-anywhere">
                                                {paper.title}
                                            </span>
                                        }
                                        hint={format.date(paper.occurredOn)}
                                        checked={ticked}
                                        disabled={
                                            !ticked &&
                                            chosen.length >= props.maxPapers
                                        }
                                        onCheckedChange={(next) => {
                                            setMissing(false);
                                            setChosen((now) =>
                                                next === true
                                                    ? [...now, paper.id]
                                                    : now.filter(
                                                          (id) =>
                                                              id !== paper.id,
                                                      ),
                                            );
                                        }}
                                    />
                                </li>
                            );
                        })}
                    </ul>
                )}
                {list.hasMore ? (
                    <LoadMore
                        onClick={list.loadMore}
                        loading={list.loadingMore}
                        failed={list.moreFailed}
                    />
                ) : null}
                <FieldError>
                    {missing ? t('rx_report.papers_missing') : undefined}
                </FieldError>
                <Button asChild variant="secondary" className={wrapButton}>
                    <Link href={props.uploadUrl}>{t('rx_report.add')}</Link>
                </Button>
            </AccountCard>
            <FormField
                label={t('rx_report.note')}
                hint={t('rx_report.note_hint')}
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={4}
                        maxLength={props.noteMax}
                        value={note}
                        onChange={(event) => setNote(event.target.value)}
                    />
                )}
            </FormField>
            {problem === null ? null : (
                <Alert tone="danger" announce title={problem} />
            )}
            <div className="flex flex-col items-start gap-3">
                <p className="text-body text-text-secondary">
                    {props.sharedUntil === null
                        ? t('rx_report.shared_hours', { n: props.answerHours })
                        : t(
                              props.sharedUntil === props.until
                                  ? 'rx_report.shared'
                                  : 'rx_report.shared_late',
                              { date: format.dateTime(props.sharedUntil) },
                          )}
                </p>
                <Button type="submit" loading={busy} className={wrapButton}>
                    {t('rx_report.send')}
                </Button>
            </div>
        </form>
    );
}
