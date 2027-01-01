// What our people write in a complaint: a note, a word to the person, our answer, the hand-over as an incident, and a question to the doctor
// (plan-WP-15 decisions 27 and 29). Each goes with a key, so a second press writes nothing twice.
import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { DateText } from '@/kit/display/text';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import { useKeyedSend } from '@/kit/support/use-keyed-send';
import type { ComplaintPage } from '@/types/complaint-pages';

const MOST_LETTERS = 2000;
const WAYS = ['note', 'reply', 'resolve', 'escalate'] as const;

type Way = (typeof WAYS)[number];

export function WriteInCase({ page }: { page: ComplaintPage }) {
    const { t } = useI18n();
    const { url } = usePage();
    const [path = ''] = url.split('?');
    const { complaint, urls } = page;
    const [way, setWay] = useState<Way>('note');
    const [text, setText] = useState('');
    const [isSure, setSure] = useState(false);
    const [isMissing, setMissing] = useState(false);
    const [kind, setKind] = useState<string | undefined>();
    const [severity, setSeverity] = useState<string | undefined>();
    const { send, busy, errors } = useKeyedSend();
    const isForPerson = way === 'reply' || way === 'resolve';
    const isUnheard =
        way === 'resolve' &&
        complaint.doctor !== null &&
        !complaint.doctor.isHeard;

    return (
        <AdminCard title={t('complaints_desk.write')}>
            <form
                noValidate
                className="flex flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    const typed = text.trim();
                    const isUnsaid =
                        typed === '' ||
                        (way === 'escalate' &&
                            (kind === undefined || severity === undefined));
                    setMissing(isUnsaid);

                    if (!isUnsaid) {
                        send({
                            url: urls[way],
                            data: isForPerson
                                ? {
                                      body: typed,
                                      urgent_at: complaint.urgentAt,
                                      ...(isUnheard
                                          ? { without_doctor: isSure }
                                          : {}),
                                  }
                                : {
                                      note: typed,
                                      ...(way === 'escalate'
                                          ? { kind, severity }
                                          : {}),
                                  },
                            doneAt: path,
                            onDone: () => {
                                setText('');
                                setSure(false);
                                setKind(undefined);
                                setSeverity(undefined);
                                setWay('note');
                            },
                        });
                    }
                }}
            >
                <OtherErrors
                    errors={errors}
                    fields={[
                        'note',
                        'body',
                        'without_doctor',
                        'kind',
                        'severity',
                    ]}
                />
                <LimitLine sending={busy} />
                <RadioGroup
                    label={t('complaints_desk.write.what')}
                    value={way}
                    disabled={busy}
                    options={WAYS.filter(
                        (value) =>
                            value !== 'escalate' ||
                            complaint.state !== 'escalated',
                    ).map((value) => ({
                        value,
                        label: t(`complaints_desk.write.${value}`),
                    }))}
                    onChange={setWay}
                />
                {way === 'escalate' ? (
                    <>
                        <RadioGroup
                            label={t('incident.kind_label')}
                            value={kind}
                            disabled={busy}
                            error={
                                isMissing && kind === undefined
                                    ? t('incident.kind_missing')
                                    : errors.kind
                            }
                            options={page.incident.kinds.map((value) => ({
                                value,
                                label: t(`incident.kind.${value}`),
                            }))}
                            onChange={setKind}
                        />
                        <RadioGroup
                            label={t('incident.severity_label')}
                            value={severity}
                            disabled={busy}
                            error={
                                isMissing && severity === undefined
                                    ? t('incident.severity_missing')
                                    : errors.severity
                            }
                            options={page.incident.severities.map((value) => ({
                                value,
                                label: t(`incident.severity.${value}`),
                            }))}
                            onChange={setSeverity}
                        />
                    </>
                ) : null}
                <FormField
                    label={t('complaints_desk.write.words')}
                    hint={
                        way === 'escalate'
                            ? t('complaints_desk.write.incident_hint', {
                                  count: page.incident.wordsMin,
                              })
                            : t(
                                  !isForPerson
                                      ? 'complaints_desk.write.note_hint'
                                      : complaint.who === 'contact_page'
                                        ? 'complaints_desk.write.contact_hint'
                                        : 'complaints_desk.write.reply_hint',
                              )
                    }
                    error={
                        isMissing && text.trim() === ''
                            ? t('forms.required')
                            : (errors.note ?? errors.body)
                    }
                    required
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            value={text}
                            maxLength={MOST_LETTERS}
                            disabled={busy}
                            onChange={(event) => setText(event.target.value)}
                        />
                    )}
                </FormField>
                {isUnheard ? (
                    <Checkbox
                        label={t('complaints_desk.not_heard')}
                        checked={isSure}
                        disabled={busy}
                        error={errors.without_doctor}
                        onCheckedChange={(checked) => setSure(checked === true)}
                    />
                ) : null}
                <Button type="submit" loading={busy} className="self-start">
                    {t('complaints_desk.save')}
                </Button>
            </form>
        </AdminCard>
    );
}

export function Questions({ page }: { page: ComplaintPage }) {
    const { t } = useI18n();
    const { complaint } = page;
    const isWaiting = complaint.questions.some(
        ({ answeredAt }) => answeredAt === null,
    );

    return (
        <AdminCard
            title={t('complaints_desk.questions')}
            description={t('complaints_desk.questions.hint')}
        >
            {complaint.questions.length === 0 ? null : (
                <ol className="flex flex-col gap-4">
                    {complaint.questions.map((one) => (
                        <li
                            key={one.id}
                            className="flex flex-col gap-1 border-t border-border-default pt-3 first:border-t-0 first:pt-0"
                        >
                            <p className="flex flex-wrap items-baseline gap-x-2 text-small text-text-secondary">
                                <span className="text-body-strong break-words text-text-primary">
                                    {one.askedBy ??
                                        t('complaints_desk.somebody')}
                                </span>
                                <DateText value={one.askedAt} mode="datetime" />
                                {one.namesVisit ? (
                                    <span>
                                        {t('complaints_desk.questions.named')}
                                    </span>
                                ) : null}
                            </p>
                            <p className="text-body break-words whitespace-pre-line text-text-primary">
                                {one.question}
                            </p>
                            {one.answer === null ? (
                                <Waits until={one.answerBy} />
                            ) : (
                                <div className="flex flex-col gap-1 rounded-md bg-surface-sunken p-3">
                                    <h3 className="text-body-strong text-text-primary">
                                        {t('complaints_desk.questions.answer')}
                                    </h3>
                                    <p className="text-body break-words whitespace-pre-line text-text-primary">
                                        {one.answer}
                                    </p>
                                </div>
                            )}
                        </li>
                    ))}
                </ol>
            )}
            {complaint.may.ask && !isWaiting ? <Ask page={page} /> : null}
        </AdminCard>
    );
}

function Waits({ until }: { until: string }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <p className="text-body text-text-secondary">
            {t('complaints_desk.questions.waits', {
                time: format.dateTime(until),
            })}
        </p>
    );
}

function Ask({ page }: { page: ComplaintPage }) {
    const { t } = useI18n();
    const { url } = usePage();
    const [path = ''] = url.split('?');
    const { complaint, urls, askDays } = page;
    const [question, setQuestion] = useState('');
    const [namesVisit, setNamesVisit] = useState(false);
    const [isMissing, setMissing] = useState(false);
    const { send, busy, errors } = useKeyedSend();
    const people = complaint.doctor?.peopleThatDay ?? null;

    return (
        <form
            noValidate
            className="flex flex-col gap-4 border-t border-border-default pt-4"
            onSubmit={(event) => {
                event.preventDefault();
                const typed = question.trim();
                setMissing(typed === '');

                if (typed !== '') {
                    send({
                        url: urls.ask,
                        data: { question: typed, names_visit: namesVisit },
                        doneAt: path,
                        onDone: () => {
                            setQuestion('');
                            setNamesVisit(false);
                        },
                    });
                }
            }}
        >
            <OtherErrors errors={errors} fields={['question', 'names_visit']} />
            <LimitLine sending={busy} />
            <FormField
                label={t('complaints_desk.questions.ask')}
                hint={t('complaints_desk.questions.days', { n: askDays })}
                error={isMissing ? t('forms.required') : errors.question}
                required
            >
                {(control) => (
                    <Textarea
                        {...control}
                        value={question}
                        maxLength={MOST_LETTERS}
                        disabled={busy}
                        onChange={(event) => setQuestion(event.target.value)}
                    />
                )}
            </FormField>
            {people === null ? null : (
                <p className="text-body text-text-primary">
                    {t('complaints_desk.questions.guess', { count: people })}
                </p>
            )}
            {complaint.may.nameVisit ? (
                <Checkbox
                    label={t('complaints_desk.questions.name_visit')}
                    hint={t('complaints_desk.questions.name_visit_hint')}
                    checked={namesVisit}
                    disabled={busy}
                    error={errors.names_visit}
                    onCheckedChange={(checked) =>
                        setNamesVisit(checked === true)
                    }
                />
            ) : null}
            <Button
                type="submit"
                variant="secondary"
                loading={busy}
                className="self-start"
            >
                {t('complaints_desk.questions.send')}
            </Button>
        </form>
    );
}
