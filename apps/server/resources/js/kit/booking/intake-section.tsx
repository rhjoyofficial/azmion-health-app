// The form before the consult (plan-WP-12 decision 27): the questions of the published template, saved as a whole with the version
// it was read in. The words are health words: they live in this page only, never in the storage of the phone, which a family
// shares.
//
// Typed words are never lost: not by a refusal, a dead line, a second tab (the saved text is shown beside them), nor by the end
// of the held time (the server still takes them, and `earlier` offers them to the next booking).
import { useImperativeHandle, useRef, useState } from 'react';
import type { ReactNode, Ref } from 'react';
import { AccountCard } from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { useVersionedForm } from '@/kit/data/use-versioned-form';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    IntakeAnswer,
    IntakeQuestion,
    IntakeStep,
    OtherReaders,
} from '@/types/booking-pages';
import { useUnsaved } from './leave-guard';
import { LostLine } from './lost-line';
import { ReadersLine } from './readers-line';
import { partOf, useSend } from './use-send';

/** As SaveIntake holds them. The server decides; these only say it earlier. */
const SHORTEST = 3;
const LONGEST = 2000;
const LONGEST_LINE = 200;

export type SaveOptions = {
    /** The person pressed something else, so a form that is not complete is neither marked nor shown. */
    isQuiet?: boolean;
    /** Whoever asks says beside its own button what became of it, and takes the focus there. */
    isAnswered?: boolean;
};

export type IntakeHandle = {
    /** Saves what is typed and not saved yet, then goes on; `failed` when it could not. */
    saveFirst: (waiting: Waiting, options?: SaveOptions) => void;
};

/** Who goes on after the words. True = another write follows at once (use-send.ts). */
export type Waiting = {
    next: (isElsewhere: boolean) => boolean | void;
    failed: (isUnknown?: boolean) => boolean | void;
    dropped: () => void;
};

type Answers = Record<string, string>;

function answersOf(rows: IntakeAnswer[]): Answers {
    return Object.fromEntries(rows.map((row) => [row.question, row.answer]));
}

/** What the server would store: trimmed, one spelling, without the empty ones. */
function kept(answers: Answers): Answers {
    return Object.fromEntries(
        Object.entries(answers)
            .map(([id, text]) => [
                id,
                text.replaceAll('\r\n', '\n').trim().normalize('NFC'),
            ])
            .filter(([, text]) => text !== ''),
    );
}

function sameAnswers(a: Answers, b: Answers): boolean {
    const [one, two] = [kept(a), kept(b)];
    const ids = Object.keys(one);

    return (
        ids.length === Object.keys(two).length &&
        ids.every((id) => one[id] === two[id])
    );
}

export function IntakeSection({
    step,
    readers,
    ref,
}: {
    step: IntakeStep;
    readers: OtherReaders | null;
    /** For a page with a button that leaves it ("Pay"). */
    ref?: Ref<IntakeHandle>;
}) {
    const { t } = useI18n();

    return (
        <AccountCard
            title={t('booking_steps.form.title')}
            // Once nothing can be written any more, the sentence about changing it would be untrue.
            description={
                step.saveUrl === null
                    ? undefined
                    : t('booking_steps.form.intro')
            }
        >
            <ReadersLine readers={readers} />
            {step.saveUrl === null ? (
                <WrittenAnswers step={step} />
            ) : (
                <IntakeFields step={step} saveUrl={step.saveUrl} handle={ref} />
            )}
        </AccountCard>
    );
}

/** After the start of the consult: what was written, to read. */
function WrittenAnswers({ step }: { step: IntakeStep }) {
    const { t } = useI18n();
    const words = useQuestionWords();
    const answers = answersOf(step.answers);
    const written = step.questions.filter((one) => answers[one.id]);

    if (written.length === 0) {
        return (
            <p className="text-body text-text-secondary">
                {t('booking_steps.form.nothing')}
            </p>
        );
    }

    return (
        <dl className="flex flex-col gap-3">
            {written.map((question) => (
                <div key={question.id} className="flex flex-col gap-1">
                    <dt className="text-label text-text-secondary">
                        {words.label(question)}
                    </dt>
                    <dd className="text-body break-words whitespace-pre-line text-text-primary">
                        {words.answer(question, answers[question.id])}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

function useQuestionWords() {
    const { locale } = useI18n();

    return {
        label: (question: IntakeQuestion) =>
            locale === 'bn' ? question.labelBn : question.labelEn,
        option: (option: { labelBn: string; labelEn: string }) =>
            locale === 'bn' ? option.labelBn : option.labelEn,
        answer: (question: IntakeQuestion, answer: string): string => {
            const option = question.options.find((one) => one.id === answer);

            if (option === undefined) {
                return answer;
            }

            return locale === 'bn' ? option.labelBn : option.labelEn;
        },
    };
}

function IntakeFields({
    step,
    saveUrl,
    handle,
}: {
    step: IntakeStep;
    saveUrl: string;
    handle?: Ref<IntakeHandle>;
}) {
    const { t } = useI18n();
    const { questions } = step;
    const stored = answersOf(step.answers);
    const form = useVersionedForm(
        { version: step.version, values: stored },
        sameAnswers,
    );
    const { busy, lost, errors, clear, send } = useSend();
    const [found, setFound] = useState<Record<string, string>>({});
    const [saved, setSaved] = useState(false);
    const [taken, setTaken] = useState(false);
    const fields = useRef<HTMLFormElement>(null);
    /** Who goes on when the words that are on their way have arrived: "Pay", or the recorder. */
    const waits = useRef<Waiting | null>(null);

    useUnsaved('words', form.touched);

    const change = (id: string, text: string) => {
        setSaved(false);
        setFound((now) =>
            Object.fromEntries(
                Object.entries(now).filter(([field]) => field !== id),
            ),
        );
        form.setTyped((now) => ({ ...now, [id]: text }));
    };

    const check = (): Record<string, string> => {
        const answers = kept(form.typed);

        return Object.fromEntries(
            questions.flatMap((question) => {
                const length = Array.from(answers[question.id] ?? '').length;

                if (!question.required || length >= SHORTEST) {
                    return [];
                }

                return [
                    [
                        question.id,
                        t(
                            length === 0
                                ? 'booking_steps.error.required'
                                : 'booking_steps.error.short',
                        ),
                    ],
                ];
            }),
        );
    };

    const toFirstError = () => {
        // After the refusal is on the page.
        window.setTimeout(() => {
            fields.current
                ?.querySelector<HTMLElement>(
                    '[aria-invalid="true"] button, textarea[aria-invalid="true"], input[aria-invalid="true"]',
                )
                ?.focus();
        });
    };

    /** Whoever waits now: that may be somebody who came while the words were on their way. */
    const took = () => {
        const then = waits.current;

        waits.current = null;

        return then;
    };

    const save = (
        version = form.version,
        waiting: Waiting | null = null,
        { isQuiet = false, isAnswered = false }: SaveOptions = {},
    ) => {
        const wrong = check();

        if (isQuiet && Object.keys(wrong).length > 0) {
            waiting?.failed();

            return;
        }

        clear();
        setSaved(false);
        setFound(wrong);

        if (Object.keys(wrong).length > 0) {
            if (!isAnswered) {
                toFirstError();
            }
            waiting?.failed();

            return;
        }

        const sent = form.typed;
        waits.current = waiting;

        send(
            'put',
            saveUrl,
            { answers: kept(sent), version },
            {
                saves: 'words',
                onDone: (page, isElsewhere) => {
                    const now = partOf<IntakeStep>(page, 'intake');

                    if (now !== null) {
                        form.saved(
                            {
                                version: now.version,
                                values: answersOf(now.answers),
                            },
                            sent,
                        );
                    }

                    setTaken(false);
                    setSaved(true);

                    return took()?.next(isElsewhere);
                },
                onRefused: () => {
                    if (!isQuiet && !isAnswered) {
                        toFirstError();
                    }

                    return took()?.failed();
                },
                onInterrupted: () => took()?.dropped(),
            },
        );
    };

    useImperativeHandle(handle, () => ({
        saveFirst: (waiting, options) => {
            if (busy) {
                // The last press counts.
                took()?.dropped();
                waits.current = waiting;
            } else if (form.touched) {
                save(form.version, waiting, options);
            } else {
                waiting.next(false);
            }
        },
    }));

    const errorOf = (id: string) => found[id] ?? errors[`answers.${id}`];
    const showEarlier = step.earlier !== null && !form.touched && !taken;

    return (
        <form
            ref={fields}
            noValidate
            className="flex flex-col gap-5"
            onSubmit={(event) => {
                event.preventDefault();
                save();
            }}
        >
            {showEarlier && step.earlier ? (
                <Alert
                    tone="info"
                    title={t('booking_steps.form.earlier_title')}
                >
                    <div className="flex flex-col items-start gap-3">
                        <p>
                            {t('booking_steps.form.earlier_body')}{' '}
                            <DateText
                                value={step.earlier.writtenAt}
                                mode="datetime"
                            />
                        </p>
                        <Button
                            variant="secondary"
                            onClick={() => {
                                form.setTyped(
                                    answersOf(step.earlier?.answers ?? []),
                                );
                                setTaken(true);
                            }}
                        >
                            {t('booking_steps.form.earlier_take')}
                        </Button>
                    </div>
                </Alert>
            ) : null}
            {taken ? (
                <Alert
                    tone="info"
                    announce
                    title={t('booking_steps.form.earlier_taken')}
                />
            ) : null}
            <OtherErrors
                errors={errors}
                fields={questions.map((one) => `answers.${one.id}`)}
            />
            {questions.map((question) => (
                <Field
                    key={question.id}
                    question={question}
                    text={form.typed[question.id] ?? ''}
                    onChange={(text) => change(question.id, text)}
                    error={errorOf(question.id)}
                    savedText={
                        form.outdated &&
                        kept(stored)[question.id] !==
                            kept(form.typed)[question.id]
                            ? (stored[question.id] ?? '')
                            : null
                    }
                />
            ))}
            <LostLine lost={lost} what="typed_words" />
            <LimitLine sending={busy} />
            {form.outdated ? (
                <div className="flex flex-wrap gap-3">
                    <Button loading={busy} onClick={() => save(step.version)}>
                        {t('booking_steps.form.keep_mine')}
                    </Button>
                    <Button
                        variant="secondary"
                        disabled={busy}
                        onClick={() => {
                            clear();
                            form.refill();
                        }}
                    >
                        {t('booking_steps.form.take_saved')}
                    </Button>
                </div>
            ) : (
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <Button type="submit" variant="secondary" loading={busy}>
                        {t('booking_steps.form.save')}
                    </Button>
                    <p role="status" className="text-small text-text-secondary">
                        {saved
                            ? t('booking_steps.form.saved')
                            : form.touched
                              ? t('booking_steps.form.not_saved')
                              : null}
                    </p>
                </div>
            )}
        </form>
    );
}

function Field({
    question,
    text,
    onChange,
    error,
    savedText,
}: {
    question: IntakeQuestion;
    text: string;
    onChange: (text: string) => void;
    error?: string;
    /** What was saved elsewhere in the meantime; null = nothing to compare. */
    savedText: string | null;
}) {
    const { t } = useI18n();
    const words = useQuestionWords();
    let field: ReactNode;

    if (question.type === 'choice') {
        field = (
            <RadioGroup
                label={words.label(question)}
                required={question.required}
                error={error}
                value={text === '' ? null : text}
                onChange={onChange}
                options={question.options.map((option) => ({
                    value: option.id,
                    label: words.option(option),
                }))}
            />
        );
    } else {
        field = (
            <FormField
                label={words.label(question)}
                required={question.required}
                optional={!question.required}
                error={error}
            >
                {(control) =>
                    question.type === 'text' ? (
                        <TextInput
                            {...control}
                            value={text}
                            maxLength={LONGEST_LINE}
                            autoComplete="off"
                            onChange={(event) => onChange(event.target.value)}
                        />
                    ) : (
                        <Textarea
                            {...control}
                            value={text}
                            maxLength={LONGEST}
                            rows={question.required ? 4 : 2}
                            autoComplete="off"
                            onChange={(event) => onChange(event.target.value)}
                        />
                    )
                }
            </FormField>
        );
    }

    return (
        <div className="flex min-w-0 flex-col gap-2">
            {field}
            {savedText === null ? null : (
                <p className="rounded-sm bg-surface-sunken p-3 text-body break-words whitespace-pre-line text-text-primary">
                    <strong className="block text-label">
                        {t('booking_steps.form.saved_text')}
                    </strong>
                    {savedText === ''
                        ? t('booking_steps.form.saved_empty')
                        : words.answer(question, savedText)}
                </p>
            )}
        </div>
    );
}
