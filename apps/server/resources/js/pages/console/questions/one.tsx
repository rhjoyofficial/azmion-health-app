// One question of ours and the one answer of the doctor (plan-WP-15 decision 29).
import { Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { BackLink } from '@/kit/complaints/parts';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import { useKeyedSend } from '@/kit/support/use-keyed-send';
import type { QuestionPage } from '@/types/complaint-pages';

const MOST_LETTERS = 2000;

export default function Question({
    question,
    answerUrl,
    listUrl,
}: QuestionPage) {
    const { t } = useI18n();
    const format = useFormat();
    const title = t('questions.one');

    return (
        <AuthWorkArea surface="console" title={title} activeKey="questions">
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4">
                <BackLink href={listUrl} label={t('questions.back')} />
                <AdminCard>
                    <p className="text-body break-words whitespace-pre-line text-text-primary">
                        {question.question}
                    </p>
                    {question.visitAt === null ? null : (
                        <p className="text-body text-text-primary">
                            {t('questions.visit', {
                                time: format.dateTime(question.visitAt),
                            })}
                        </p>
                    )}
                    {question.answer === null ? (
                        <>
                            <p className="text-body text-text-secondary">
                                {t(
                                    question.isLate
                                        ? 'questions.late'
                                        : 'questions.until',
                                    { date: format.date(question.answerBy) },
                                )}
                            </p>
                            <Answer url={answerUrl} />
                        </>
                    ) : (
                        <div className="flex flex-col gap-1 rounded-md bg-surface-sunken p-3">
                            <h2 className="text-body-strong text-text-primary">
                                {t('questions.your_answer')}
                            </h2>
                            <p className="text-body break-words whitespace-pre-line text-text-primary">
                                {question.answer}
                            </p>
                        </div>
                    )}
                </AdminCard>
            </div>
        </AuthWorkArea>
    );
}

function Answer({ url }: { url: string }) {
    const { t } = useI18n();
    const page = usePage();
    const [path = ''] = page.url.split('?');
    const [answer, setAnswer] = useState('');
    const [isMissing, setMissing] = useState(false);
    const { send, busy, errors } = useKeyedSend();

    return (
        <form
            noValidate
            className="flex flex-col gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                const typed = answer.trim();
                setMissing(typed === '');

                if (typed !== '') {
                    send({
                        url,
                        data: { answer: typed },
                        doneAt: path,
                        onDone: () => setAnswer(''),
                    });
                }
            }}
        >
            <OtherErrors errors={errors} fields={['answer']} />
            <LimitLine sending={busy} />
            <FormField
                label={t('questions.your_answer')}
                hint={t('questions.answer_hint')}
                error={isMissing ? t('forms.required') : errors.answer}
                required
            >
                {(control) => (
                    <Textarea
                        {...control}
                        value={answer}
                        maxLength={MOST_LETTERS}
                        disabled={busy}
                        onChange={(event) => setAnswer(event.target.value)}
                    />
                )}
            </FormField>
            <Button type="submit" loading={busy} className="self-start">
                {t('questions.send')}
            </Button>
        </form>
    );
}
