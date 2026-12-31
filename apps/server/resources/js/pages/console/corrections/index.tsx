// "Please correct my record" (plan-WP-19 decision 27): the requests about papers this doctor signed. The doctor corrects the paper in its
// consult and says so here, or says no with the reason. What the patient wrote is HEALTH DATA.
import { Head, Link, router } from '@inertiajs/react';
import { FileCheck } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { CorrectionRow, CorrectionsPage } from '@/types/accounts-pages';

const WORDS_MIN = 10;

export default function Corrections({ requests }: CorrectionsPage) {
    const { t } = useI18n();
    const title = t('corrections.title');
    const { next } = requests.links;

    return (
        <AuthWorkArea surface="console" title={title} activeKey="corrections">
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <p className="text-body text-text-secondary">
                    {t('corrections.intro')}
                </p>
                {requests.data.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={FileCheck}
                        title={t('corrections.none')}
                        message={t('corrections.none_message')}
                    />
                ) : (
                    requests.data.map((row) => (
                        <OneRequest key={row.requestId} row={row} />
                    ))
                )}
                {next ? (
                    <Button asChild variant="secondary" className="self-start">
                        <Link href={next}>{t('data.pagination.next')}</Link>
                    </Button>
                ) : null}
            </div>
        </AuthWorkArea>
    );
}

function OneRequest({ row }: { row: CorrectionRow }) {
    const { t } = useI18n();
    const format = useFormat();
    const [answer, setAnswer] = useState<string | undefined>();
    const [words, setWords] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [isBusy, setIsBusy] = useState(false);
    const { answerUrl } = row;
    const other = Object.entries(errors).find(
        ([field]) => !['answer', 'words'].includes(field),
    )?.[1];

    const send = () => {
        if (answerUrl === null || isBusy) {
            return;
        }
        const missing: Record<string, string> = {};
        if (answer === undefined) {
            missing.answer = t('corrections.answer_missing');
        }
        if (Array.from(words.trim()).length < WORDS_MIN) {
            missing.words = t('corrections.words_short', { count: WORDS_MIN });
        }
        setErrors(missing);
        if (Object.keys(missing).length > 0) {
            return;
        }
        setIsBusy(true);
        router.post(
            answerUrl,
            { answer: answer ?? '', words: words.trim() },
            {
                preserveScroll: true,
                preserveState: true,
                onError: (failed) => setErrors(failed),
                onFinish: () => setIsBusy(false),
            },
        );
    };

    return (
        <article className="flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
            <h2 className="text-h2 wrap-anywhere text-text-primary">
                {row.patient}
            </h2>
            <p className="text-small text-text-secondary">
                {t('corrections.asked', {
                    asked: format.date(row.askedAt),
                    due: format.date(row.dueAt),
                })}
            </p>
            <p className="text-body whitespace-pre-wrap text-text-primary">
                {row.details}
            </p>
            <div className="flex flex-col gap-1">
                <h3 className="text-label text-text-secondary">
                    {t('corrections.papers')}
                </h3>
                <ul className="flex flex-col">
                    {row.papers.map((paper) => (
                        <li key={paper.url}>
                            {/* A load of its own: the page of a consult has its own rules about camera and line. */}
                            <a
                                href={paper.url}
                                className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
                            >
                                {t('corrections.paper', {
                                    date: format.dateTime(paper.at),
                                })}
                            </a>
                        </li>
                    ))}
                </ul>
            </div>
            {answerUrl === null ? (
                <Alert tone="info" title={t('corrections.off')} />
            ) : (
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        send();
                    }}
                >
                    {other === undefined ? null : (
                        <Alert tone="danger" title={other} announce />
                    )}
                    <RadioGroup
                        label={t('corrections.answer')}
                        value={answer}
                        onChange={setAnswer}
                        error={errors.answer}
                        options={(['corrected', 'refused'] as const).map(
                            (value) => ({
                                value,
                                label: t(`corrections.answer.${value}`),
                            }),
                        )}
                    />
                    <FormField
                        label={t('corrections.words')}
                        hint={t('corrections.words_hint')}
                        error={errors.words}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={3}
                                maxLength={1000}
                                value={words}
                                onChange={(event) =>
                                    setWords(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <Button
                        type="submit"
                        className="self-start"
                        loading={isBusy}
                    >
                        {t('corrections.send')}
                    </Button>
                </form>
            )}
        </article>
    );
}
