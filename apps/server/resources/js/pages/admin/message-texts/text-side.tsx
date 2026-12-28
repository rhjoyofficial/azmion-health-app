// One language of a message text: what is sent now, the draft with its form, the earlier words.
import { RotateCcw, Save, Send } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { useVersionedForm } from '@/kit/data/use-versioned-form';
import type { Versioned } from '@/kit/data/use-versioned-form';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import { OurNameTyped } from './our-name';
import { Preview, WrittenBy } from './parts';
import type {
    MessageLanguage,
    MessageTextOld,
    MessageTextPage,
    MessageTextSide,
    MessageTextWords,
} from './types';
import type { TextWrite } from './use-text-write';

const LONGEST = { title: 120, body: 1000 };

type Words = { title: string; body: string };

/** Words that an admin wants to send out, and what a yes does. */
export type AskToSend = {
    kind: 'publish' | 'restore';
    language: MessageLanguage;
    words: MessageTextWords;
    onYes: (accepted: { accept_parts?: number }) => void;
};

const wordsOf = ({ title, body }: MessageTextWords): Words => ({
    title: title ?? '',
    body,
});

/** What the form stands on: the draft, or the words that are sent when there is none. */
const recordOf = (side: MessageTextSide): Versioned<Words> => ({
    version: side.version,
    values: wordsOf(side.draft ?? side.live),
});

const isSame = (a: Words, b: Words) =>
    a.title.trim() === b.title.trim() && a.body.trim() === b.body.trim();

export function TextSide({
    page,
    language,
    send,
    busy,
    onAsk,
}: {
    page: MessageTextPage;
    language: MessageLanguage;
    send: (write: TextWrite) => void;
    busy: string | null;
    onAsk: (asked: AskToSend | null) => void;
}) {
    const { t } = useI18n();
    const side = page.texts[language];
    const { live, draft } = side;
    const form = useVersionedForm(recordOf(side), isSame);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [hasKept, setKept] = useState(false);
    const hasTitle = page.channel !== 'sms';
    const isWaiting = draft !== null && !isSame(wordsOf(draft), wordsOf(live));

    const write = (
        name: string,
        url: string,
        data: TextWrite['data'],
        onDone: TextWrite['onDone'] = () => undefined,
    ) => {
        setErrors({});
        send({
            name: `${language}-${name}`,
            url,
            data,
            onDone,
            onRefused: setErrors,
            onEnd: () => onAsk(null),
        });
    };

    const save = () => {
        const sent = form.typed;

        write(
            'save',
            side.saveUrl,
            {
                ...(hasTitle ? { title: sent.title } : {}),
                body: sent.body,
                // The version these words were typed on, never a newer one.
                version: form.version,
            },
            (answer) => {
                setKept(false);
                form.saved(
                    recordOf(
                        (answer.props as unknown as MessageTextPage).texts[
                            language
                        ],
                    ),
                    sent,
                );
            },
        );
    };

    const ask = (
        kind: AskToSend['kind'],
        words: MessageTextWords,
        url: string,
    ) =>
        onAsk({
            kind,
            language,
            words,
            // The version of the page as the admin sees it: other words than these are refused.
            onYes: (accepted) =>
                write(kind, url, { version: side.version, ...accepted }),
        });

    return (
        <AdminCard title={t(`message_texts.lang.${language}`)}>
            <section className="flex flex-col gap-2">
                <h3 className="text-body-strong text-text-primary">
                    {t('message_texts.live.title')}
                </h3>
                <Preview words={live} language={language} />
                <WrittenBy words={live} />
            </section>
            <section className="flex flex-col gap-4 border-t border-border-default pt-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h3 className="text-body-strong text-text-primary">
                        {t(
                            draft === null
                                ? 'message_texts.draft.start'
                                : 'message_texts.draft.title',
                        )}
                    </h3>
                    {draft === null ? null : (
                        <Badge tone={isWaiting ? 'warning' : 'neutral'}>
                            {t(
                                isWaiting
                                    ? 'message_texts.draft.waits'
                                    : 'message_texts.draft.same',
                            )}
                        </Badge>
                    )}
                </div>
                {draft === null ? (
                    <p className="text-small text-text-secondary">
                        {t('message_texts.draft.start_hint')}
                    </p>
                ) : null}
                <OtherErrors
                    errors={errors}
                    fields={hasTitle ? ['title', 'body'] : ['body']}
                />
                {form.outdated ? (
                    <OtherWords
                        words={draft ?? live}
                        language={language}
                        onKeep={() => {
                            form.rebase(recordOf(side));
                            setKept(true);
                        }}
                        onTake={form.refill}
                    />
                ) : null}
                {hasKept && !form.outdated && form.touched ? (
                    <p role="status" className="text-small text-text-secondary">
                        {t('message_texts.changed.kept')}
                    </p>
                ) : null}
                <WordsForm
                    page={page}
                    language={language}
                    typed={form.typed}
                    onType={form.setTyped}
                    errors={errors}
                    onSave={save}
                    isSaving={busy === `${language}-save`}
                    canSave={form.touched && !form.outdated && busy === null}
                />
                {draft === null ? null : (
                    <div className="flex flex-col gap-2">
                        <h4 className="text-label text-text-primary">
                            {t('message_texts.preview')}
                        </h4>
                        <Preview words={draft} language={language} />
                        <WrittenBy words={draft} />
                    </div>
                )}
                {!isWaiting || draft === null ? null : side.publishUrl ===
                  null ? (
                    <Alert
                        tone="info"
                        title={t('message_texts.publish.by_admin')}
                    />
                ) : (
                    <div className="flex flex-col items-start gap-2">
                        <Button
                            icon={Send}
                            disabled={form.touched || busy !== null}
                            loading={busy === `${language}-publish`}
                            aria-describedby={
                                form.touched ? `unsaved-${language}` : undefined
                            }
                            onClick={() =>
                                ask('publish', draft, side.publishUrl ?? '')
                            }
                        >
                            {t('message_texts.publish')}
                        </Button>
                        {form.touched ? (
                            <p
                                id={`unsaved-${language}`}
                                className="text-small text-text-secondary"
                            >
                                {t('message_texts.publish.unsaved')}
                            </p>
                        ) : null}
                    </div>
                )}
            </section>
            <EarlierWords
                old={side.old}
                language={language}
                busy={busy !== null}
                onRestore={(words, url) => ask('restore', words, url)}
            />
        </AdminCard>
    );
}

/** What somebody else has saved meanwhile, above the words that are typed here. */
function OtherWords({
    words,
    language,
    onKeep,
    onTake,
}: {
    words: MessageTextWords;
    language: MessageLanguage;
    onKeep: () => void;
    onTake: () => void;
}) {
    const { t } = useI18n();
    const box = useRef<HTMLDivElement>(null);

    // They come as the answer to a press further down.
    useEffect(() => {
        box.current?.scrollIntoView?.({ block: 'center' });
    }, []);

    return (
        <div ref={box}>
            <Alert
                tone="warning"
                title={t('message_texts.changed.title')}
                announce
            >
                <div className="flex flex-col gap-3">
                    <p>{t('message_texts.changed.body')}</p>
                    <Preview words={words} language={language} />
                    <WrittenBy words={words} />
                    <div className="flex flex-wrap gap-2">
                        <Button variant="secondary" onClick={onKeep}>
                            {t('message_texts.changed.keep')}
                        </Button>
                        <Button variant="secondary" onClick={onTake}>
                            {t('message_texts.changed.take')}
                        </Button>
                    </div>
                </div>
            </Alert>
        </div>
    );
}

function WordsForm({
    page,
    language,
    typed,
    onType,
    errors,
    onSave,
    isSaving,
    canSave,
}: {
    page: MessageTextPage;
    language: MessageLanguage;
    typed: Words;
    onType: (next: (now: Words) => Words) => void;
    errors: Record<string, string>;
    onSave: () => void;
    isSaving: boolean;
    canSave: boolean;
}) {
    const { t } = useI18n();
    const { values, titleValues, mustKeep } = page.texts[language];
    const hasTitle = page.channel !== 'sms';
    const body = useRef<HTMLTextAreaElement>(null);
    const title = useRef<HTMLInputElement>(null);

    /** Where the cursor stands, or at the end. */
    const insert = (name: keyof Words, value: string) => {
        const field = name === 'body' ? body.current : title.current;
        const from = field?.selectionStart ?? typed[name].length;
        const to = field?.selectionEnd ?? from;
        const word = `{{${value}}}`;

        onType((now) => ({
            ...now,
            [name]: now[name].slice(0, from) + word + now[name].slice(to),
        }));
        // After React has put the new words in, or the cursor would jump to the end.
        requestAnimationFrame(() => {
            field?.focus();
            field?.setSelectionRange(from + word.length, from + word.length);
        });
    };

    return (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();

                if (canSave) {
                    onSave();
                }
            }}
        >
            {hasTitle ? (
                <FormField
                    label={t('message_texts.field.title')}
                    error={errors.title}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            ref={title}
                            lang={language}
                            maxLength={LONGEST.title}
                            autoComplete="off"
                            value={typed.title}
                            onChange={(event) => {
                                const words = event.target.value;
                                onType((now) => ({ ...now, title: words }));
                            }}
                        />
                    )}
                </FormField>
            ) : null}
            {hasTitle ? (
                <div className="flex flex-col gap-2">
                    <OurNameTyped
                        words={typed.title}
                        field={t('message_texts.field.title')}
                        onReplace={(words) =>
                            onType((now) => ({ ...now, title: words }))
                        }
                    />
                    <ValueButtons
                        values={titleValues}
                        field={t('message_texts.field.title')}
                        onPress={(value) => insert('title', value)}
                    />
                    <p className="text-caption-regular text-text-secondary">
                        {t('message_texts.values.in_title')}
                    </p>
                </div>
            ) : null}
            <FormField
                label={t('message_texts.field.body')}
                error={errors.body}
                hint={
                    page.channel === 'sms'
                        ? `${t('message_texts.parts.after_save')} ${t('message_texts.parts.hint')}`
                        : undefined
                }
                required
            >
                {(control) => (
                    <Textarea
                        {...control}
                        ref={body}
                        lang={language}
                        rows={5}
                        maxLength={LONGEST.body}
                        value={typed.body}
                        onChange={(event) => {
                            const words = event.target.value;
                            onType((now) => ({ ...now, body: words }));
                        }}
                    />
                )}
            </FormField>
            <OurNameTyped
                words={typed.body}
                field={t('message_texts.field.body')}
                onReplace={(words) =>
                    onType((now) => ({ ...now, body: words }))
                }
            />
            <div
                role="group"
                aria-label={t('message_texts.values.title')}
                className="flex flex-col gap-2"
            >
                <p className="text-label text-text-primary">
                    {t('message_texts.values.title')}
                </p>
                <p className="text-caption-regular text-text-secondary">
                    {t('message_texts.values.hint')}
                </p>
                <ValueButtons
                    values={values}
                    mustKeep={mustKeep}
                    onPress={(value) => insert('body', value)}
                />
                {mustKeep.length === 0 ? null : (
                    <p className="text-caption-regular text-text-secondary">
                        <span aria-hidden className="text-text-danger">
                            *{' '}
                        </span>
                        {t('message_texts.values.must', {
                            name: mustKeep
                                .map((value) =>
                                    t(`message_texts.value.${value}`),
                                )
                                .join(', '),
                        })}
                    </p>
                )}
            </div>
            {page.channel === 'in_app' ? null : (
                <p className="text-caption-regular text-text-secondary">
                    {t('message_texts.rules.body', {
                        brand: t('message_texts.value.brand'),
                    })}
                </p>
            )}
            <Button
                type="submit"
                variant="secondary"
                icon={Save}
                disabled={!canSave && !isSaving}
                loading={isSaving}
                className="self-start"
            >
                {t('message_texts.save')}
            </Button>
        </form>
    );
}

function EarlierWords({
    old,
    language,
    busy,
    onRestore,
}: {
    old: MessageTextOld[];
    language: MessageLanguage;
    busy: boolean;
    onRestore: (words: MessageTextWords, url: string) => void;
}) {
    const { t } = useI18n();

    return (
        <section className="flex flex-col gap-3 border-t border-border-default pt-4">
            <h3 className="text-body-strong text-text-primary">
                {t('message_texts.old.title')}
            </h3>
            {old.length === 0 ? (
                <p className="text-small text-text-secondary">
                    {t('message_texts.old.none')}
                </p>
            ) : (
                <ul className="flex flex-col gap-4">
                    {old.map(({ restoreUrl, ...words }) => (
                        <li key={words.id} className="flex flex-col gap-2">
                            <Preview words={words} language={language} />
                            <WrittenBy words={words} />
                            {restoreUrl === null ? null : (
                                <Button
                                    variant="secondary"
                                    icon={RotateCcw}
                                    disabled={busy}
                                    className="self-start"
                                    onClick={() => onRestore(words, restoreUrl)}
                                >
                                    {t('message_texts.old.restore', {
                                        n: words.number,
                                    })}
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

/** What can be filled in, each with its plain name; a press puts it where the cursor stood. */
function ValueButtons({
    values,
    mustKeep = [],
    field,
    onPress,
}: {
    values: string[];
    mustKeep?: string[];
    /** Said with the name of the button, when it is not the words that it goes into. */
    field?: string;
    onPress: (value: string) => void;
}) {
    const { t } = useI18n();

    return (
        <ul className="flex flex-wrap gap-2">
            {values.map((value) => {
                const name = t(`message_texts.value.${value}`);
                const press = t('message_texts.values.insert', { name });

                return (
                    <li key={value}>
                        <button
                            type="button"
                            aria-label={field ? `${press}, ${field}` : press}
                            onClick={() => onPress(value)}
                            className="inline-flex min-h-touch max-w-full flex-wrap items-center gap-x-2 rounded-md border border-border-default bg-surface-card px-3 text-label text-text-link"
                        >
                            {name}
                            {mustKeep.includes(value) ? (
                                <span aria-hidden className="text-text-danger">
                                    *
                                </span>
                            ) : null}
                        </button>
                    </li>
                );
            })}
        </ul>
    );
}
