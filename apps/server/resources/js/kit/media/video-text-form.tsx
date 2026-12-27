// The words of a health video (plan-WP-23, 23a): title, description, topic, language, and whether somebody speaks. Doctors and
// staff have the same form; what differs comes in as a prop. The server checks everything again.
import { usePage } from '@inertiajs/react';
import { useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { ChangedElsewhere, useVersionedForm } from '@/kit/data/versioned-form';
import type { VersionedForm } from '@/kit/data/versioned-form';
import { useName } from '@/kit/doctors/own-parts';
import { Sheet } from '@/kit/feedback/sheet';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    NewVideoForm,
    VideoLanguage,
    VideoText,
    VideoTopicChoice,
} from '@/types/console-videos';
import { VideoCard } from './video-parts';
import { useVideoSend } from './video-send';
import { useNow } from './write-line';

const TITLE = { min: 3, max: 120 };
const DESCRIPTION_MAX = 2000;
const FIELDS = [
    'title',
    'description',
    'topic_id',
    'language',
    'has_speech',
] as const;
const LANGUAGES: readonly VideoLanguage[] = ['bn', 'en'];

/** As the server wants it. An empty description is none. */
function payload(text: VideoText) {
    return {
        title: text.title.trim(),
        description: text.description?.trim() || null,
        topic_id: text.topicId,
        language: text.language,
        has_speech: text.hasSpeech,
    };
}

const sameText = (a: VideoText, b: VideoText) =>
    JSON.stringify(payload(a)) === JSON.stringify(payload(b));

/** The text of the page as a form. It lives in the page, because "send" waits for typing that is not saved. */
export const useVideoText = (version: string, text: VideoText) =>
    useVersionedForm<VideoText>({ version, values: text }, sameText);

/** What the server would refuse, said before it is sent; the focus goes to the first wrong field. */
function useProblems() {
    const { t } = useI18n();

    return (text: VideoText): Record<string, string> | null => {
        const found: Record<string, string> = {};
        const { length } = text.title.trim();

        if (length < TITLE.min || length > TITLE.max) {
            found.title = t('videos_common.form.title_error', TITLE);
        }

        if (text.topicId === '') {
            found.topic_id = t('videos_common.form.topic_error');
        }

        const [first] = Object.keys(found);

        if (first === undefined) {
            return null;
        }

        focusField(first);

        return found;
    };
}

/** The fields have fixed ids: a page shows this form once. */
const idOf = (field: string) => `video-${field}`;
const focusField = (field: string) =>
    document.getElementById(idOf(field))?.focus();

function VideoTextFields({
    text,
    topics,
    errors,
    onChange,
}: {
    text: VideoText;
    topics: VideoTopicChoice[];
    errors: Record<string, string>;
    onChange: (change: Partial<VideoText>) => void;
}) {
    const { t } = useI18n();
    const nameOf = useName();

    return (
        <>
            <OtherErrors errors={errors} fields={FIELDS} />
            <FormField
                id={idOf('title')}
                label={t('videos_common.form.title')}
                hint={t('videos_common.form.title_hint', TITLE)}
                error={errors.title}
                required
            >
                {(control) => (
                    <TextInput
                        {...control}
                        maxLength={TITLE.max}
                        autoComplete="off"
                        value={text.title}
                        onChange={(event) =>
                            onChange({ title: event.target.value })
                        }
                    />
                )}
            </FormField>
            <FormField
                id={idOf('description')}
                label={t('videos_common.form.description')}
                hint={t('videos_common.form.description_hint')}
                error={errors.description}
                optional
            >
                {(control) => (
                    <Textarea
                        {...control}
                        maxLength={DESCRIPTION_MAX}
                        value={text.description ?? ''}
                        onChange={(event) =>
                            onChange({ description: event.target.value })
                        }
                    />
                )}
            </FormField>
            <FormField
                id={idOf('topic_id')}
                label={t('videos_common.form.topic')}
                error={errors.topic_id}
                required
            >
                {(control) => (
                    <Select
                        {...control}
                        options={topics.map(({ id, name }) => ({
                            value: id,
                            label: nameOf(name),
                        }))}
                        value={text.topicId}
                        onChange={(event) =>
                            onChange({ topicId: event.target.value })
                        }
                    />
                )}
            </FormField>
            <FormField
                id={idOf('language')}
                label={t('videos_common.form.language')}
                error={errors.language}
                required
            >
                {(control) => (
                    <Select
                        {...control}
                        placeholder={false}
                        options={LANGUAGES.map((language) => ({
                            value: language,
                            label: t(`videos_common.form.in.${language}`),
                        }))}
                        value={text.language}
                        onChange={(event) =>
                            onChange({
                                language: event.target.value as VideoLanguage,
                            })
                        }
                    />
                )}
            </FormField>
            <Checkbox
                id={idOf('has_speech')}
                label={t('videos_common.form.speech')}
                hint={t('videos_common.form.speech_hint')}
                error={errors.has_speech}
                checked={text.hasSpeech}
                onCheckedChange={(checked) =>
                    onChange({ hasSpeech: checked === true })
                }
            />
        </>
    );
}

/** The sheet of a new video: the words first. The server makes the video and leads to its page, where the film is chosen. */
export function NewVideoSheet({
    create,
    title,
    description,
    onClose,
}: {
    create: NewVideoForm;
    title: string;
    description: string;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const { number } = useFormat();
    const { url } = usePage();
    const formId = useId();
    const { send, busy, errors, setErrors } = useVideoSend();
    const problems = useProblems();
    const [text, setText] = useState<VideoText>({
        title: '',
        description: null,
        topicId: '',
        language: 'bn',
        hasSpeech: true,
    });

    return (
        <Sheet
            open
            onOpenChange={(open) => {
                if (!open && busy === null) {
                    onClose();
                }
            }}
            title={title}
            description={description}
            // The button stays in view while the form scrolls on a phone.
            footer={
                <div className="flex flex-wrap gap-3">
                    <Button type="submit" form={formId} loading={busy !== null}>
                        {t('videos_common.form.create')}
                    </Button>
                    <Button
                        variant="ghost"
                        disabled={busy !== null}
                        onClick={onClose}
                    >
                        {t('common.actions.cancel')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                noValidate
                className="flex flex-col gap-4 px-4 pb-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    const found = problems(text);

                    if (found !== null) {
                        setErrors(found);

                        return;
                    }

                    send({
                        method: 'post',
                        url: create.url,
                        data: payload(text),
                        withKey: true,
                        // The list this sheet stands on, without a filter: the new video is on top.
                        doneAt: url.split('?')[0]!,
                        lost: t('videos_common.form.no_answer_new'),
                    });
                }}
            >
                <VideoTextFields
                    text={text}
                    topics={create.topics}
                    errors={errors}
                    onChange={(change) =>
                        setText((now) => ({ ...now, ...change }))
                    }
                />
                <p className="text-small text-text-secondary">
                    {t('videos_common.form.create_next', {
                        mb: number(create.limits.maxMb),
                        minutes: number(create.limits.maxMinutes),
                    })}
                </p>
            </form>
        </Sheet>
    );
}

/** The words of a video that is there: a form, or only to read. */
export function VideoTextCard({
    form,
    stored,
    topics,
    saveUrl,
    reopens = false,
}: {
    form: VersionedForm<VideoText>;
    /** As the server has it: what is only read shows no typing that was never saved. */
    stored: VideoText;
    topics: VideoTopicChoice[];
    /** Null: only to read. */
    saveUrl: string | null;
    /** A save opens the video again, so it has a sense also without a change. */
    reopens?: boolean;
}) {
    const { t } = useI18n();
    const { send, busy, errors, setErrors } = useVideoSend();
    const problems = useProblems();
    const now = useNow({ form, saveUrl });
    const text = form.typed;

    if (saveUrl === null) {
        return <VideoTextShown text={stored} topics={topics} />;
    }

    return (
        <VideoCard title={t('videos_common.form.text')}>
            <form
                noValidate
                className="flex flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();

                    if (form.outdated) {
                        return;
                    }

                    const found = problems(text);

                    if (found !== null) {
                        setErrors(found);

                        return;
                    }

                    let sent = text;
                    send(
                        {
                            method: 'patch',
                            url: saveUrl,
                            data: () => {
                                const { form: fresh, saveUrl: mayStill } =
                                    now();

                                if (mayStill === null) {
                                    return 'gone';
                                }

                                if (fresh.outdated) {
                                    return 'held';
                                }
                                sent = fresh.typed;

                                return {
                                    ...payload(sent),
                                    version: fresh.version,
                                };
                            },
                            said: t('videos_common.form.saved'),
                        },
                        {
                            onDone: ({ props }) => {
                                const page = props as {
                                    version?: string;
                                    text?: VideoText | null;
                                };

                                if (page.version && page.text) {
                                    form.saved(
                                        {
                                            version: page.version,
                                            values: page.text,
                                        },
                                        sent,
                                    );
                                }
                            },
                            onRefused: (found) => {
                                const first = FIELDS.find(
                                    (field) => found[field] !== undefined,
                                );

                                if (first !== undefined) {
                                    focusField(first);
                                }
                            },
                        },
                    );
                }}
            >
                {form.outdated ? (
                    <ChangedElsewhere onReload={form.refill} />
                ) : null}
                <VideoTextFields
                    text={text}
                    topics={topics}
                    errors={errors}
                    onChange={(change) =>
                        form.setTyped((now) => ({ ...now, ...change }))
                    }
                />
                <Button
                    type="submit"
                    loading={busy !== null}
                    disabled={form.outdated}
                    className="self-start"
                >
                    {t(
                        reopens
                            ? 'videos_common.form.save_reopen'
                            : 'videos_common.form.save',
                    )}
                </Button>
            </form>
        </VideoCard>
    );
}

function VideoTextShown({
    text,
    topics,
}: {
    text: VideoText;
    topics: VideoTopicChoice[];
}) {
    const { t } = useI18n();
    const nameOf = useName();
    // Without a choice of topics the page does not know the name of this one.
    const topic = topics.find(({ id }) => id === text.topicId);
    const rows = [
        [t('videos_common.form.title'), text.title],
        [
            t('videos_common.form.description'),
            text.description || t('videos_common.form.description_none'),
        ],
        ...(topic ? [[t('videos_common.form.topic'), nameOf(topic.name)]] : []),
        [
            t('videos_common.form.language'),
            t(`videos_common.form.in.${text.language}`),
        ],
        [
            t('videos_common.form.sound'),
            t(
                text.hasSpeech
                    ? 'videos_common.form.speech'
                    : 'videos_common.form.speech_none',
            ),
        ],
    ];

    return (
        <VideoCard title={t('videos_common.form.text')}>
            <dl className="flex flex-col gap-4">
                {rows.map(([name, value]) => (
                    <div key={name} className="flex flex-col gap-0.5">
                        <dt className="text-label text-text-secondary">
                            {name}
                        </dt>
                        <dd className="text-body break-words whitespace-pre-line text-text-primary">
                            {value}
                        </dd>
                    </div>
                ))}
            </dl>
        </VideoCard>
    );
}
