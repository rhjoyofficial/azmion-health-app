// The two files of a video that are chosen by hand (plan-WP-23 decisions 10 and 24): the subtitles and the cover. A small file goes
// up in one piece; the film has a field of its own (film-upload.tsx).
import { useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { FilePicker } from '@/kit/forms/file-picker';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Asking } from './video-asking';
import { VideoCard } from './video-parts';
import { useVideoSend } from './video-send';
import { useNow } from './write-line';

const CAPTIONS_KB = 512;

type Send = { url: string; version: string };

function FileField({
    url,
    version,
    name,
    accept,
    maxBytes = Infinity,
    words,
}: Send & {
    /** The field the server reads. */
    name: 'captions' | 'cover';
    accept: string;
    maxBytes?: number;
    words: {
        label: string;
        hint: string;
        missing: string;
        tooLarge?: string;
        save: string;
        saved: string;
    };
}) {
    const id = `file-${useId()}`;
    const { send, busy, errors, setErrors } = useVideoSend();
    const now = useNow(version);
    const [file, setFile] = useState<File | null>(null);
    // A saved file leaves an empty field.
    const [round, setRound] = useState(0);
    const fail = (message: string | undefined) => {
        setErrors({ [name]: message ?? '' });
        document.getElementById(id)?.focus();
    };

    return (
        <form
            noValidate
            className="flex flex-col gap-3"
            onSubmit={(event) => {
                event.preventDefault();

                if (file === null) {
                    fail(words.missing);

                    return;
                }

                if (file.size > maxBytes) {
                    fail(words.tooLarge);

                    return;
                }

                send(
                    {
                        method: 'post',
                        url,
                        data: () => ({ [name]: file, version: now() }),
                        said: words.saved,
                    },
                    {
                        onDone: () => {
                            setFile(null);
                            setRound((now) => now + 1);
                        },
                    },
                );
            }}
        >
            <OtherErrors errors={errors} fields={[name]} />
            <FormField
                id={id}
                label={words.label}
                hint={words.hint}
                error={errors[name] || undefined}
            >
                {({ required: _required, ...control }) => (
                    <FilePicker
                        key={round}
                        {...control}
                        accept={accept}
                        onChange={(event) => {
                            setFile(event.target.files?.[0] ?? null);
                            setErrors({});
                        }}
                    />
                )}
            </FormField>
            <Button
                type="submit"
                variant="secondary"
                loading={busy !== null}
                className="self-start"
            >
                {words.save}
            </Button>
        </form>
    );
}

export function CoverField(props: Send) {
    const { t } = useI18n();

    return (
        <FileField
            {...props}
            name="cover"
            accept="image/jpeg,image/png"
            words={{
                label: t('videos_common.form.cover'),
                hint: t('videos_common.form.cover_hint'),
                missing: t('videos_common.form.cover_missing'),
                save: t('videos_common.form.cover_save'),
                saved: t('videos_common.form.cover_saved'),
            }}
        />
    );
}

export function SubtitleField({
    isThere,
    ...props
}: Send & {
    /** The film has subtitles already. */
    isThere: boolean;
}) {
    const { t } = useI18n();
    const { number } = useFormat();

    return (
        <div className="flex flex-col gap-3">
            <FileField
                {...props}
                name="captions"
                accept=".vtt,text/vtt"
                maxBytes={CAPTIONS_KB * 1024}
                words={{
                    label: t('videos_common.form.subtitles'),
                    hint: t('videos_common.form.subtitles_hint', {
                        kb: number(CAPTIONS_KB),
                    }),
                    missing: t('videos_common.form.subtitles_missing'),
                    tooLarge: t('videos_common.problem.captions_too_large'),
                    save: t('videos_common.form.subtitles_save'),
                    saved: t('videos_common.form.subtitles_saved'),
                }}
            />
            <p className="text-small text-text-secondary">
                {t(
                    isThere
                        ? 'videos_common.form.subtitles_there'
                        : 'videos_common.form.subtitles_none',
                )}
            </p>
        </div>
    );
}

/** Both in one card, or nothing while neither can be changed. */
export function VideoFilesCard({
    coverUrl,
    captionsUrl,
    filmCoverUrl,
    removeCaptionsUrl,
    isPublic,
    version,
    hasCaptions,
}: {
    /** DELETE: back to the picture out of the film. */
    filmCoverUrl: string | null;
    /** DELETE: the subtitles go. */
    removeCaptionsUrl: string | null;
    /** On the public website now: without subtitles a film with speech leaves it. */
    isPublic: boolean;
    coverUrl: string | null;
    captionsUrl: string | null;
    version: string;
    /** Null: there is no film to put subtitles under yet. */
    hasCaptions: boolean | null;
}) {
    const { t } = useI18n();

    if (hasCaptions === null || (coverUrl === null && captionsUrl === null)) {
        return null;
    }

    return (
        <VideoCard title={t('videos_common.form.files')}>
            <div className="flex flex-col gap-6">
                {captionsUrl === null ? null : (
                    <div className="flex flex-col items-start gap-3">
                        <SubtitleField
                            url={captionsUrl}
                            version={version}
                            isThere={hasCaptions}
                        />
                        {removeCaptionsUrl === null ? null : (
                            <Asking
                                button={t(
                                    'videos_common.form.subtitles_remove',
                                )}
                                title={t(
                                    'videos_common.form.subtitles_remove_title',
                                )}
                                description={t(
                                    isPublic
                                        ? 'videos_common.form.subtitles_remove_public'
                                        : 'videos_common.form.subtitles_remove_text',
                                )}
                                confirmLabel={t(
                                    'videos_common.form.subtitles_remove',
                                )}
                                write={() => ({
                                    method: 'delete',
                                    url: removeCaptionsUrl,
                                    data: { version },
                                    said: t(
                                        'videos_common.form.subtitles_removed',
                                    ),
                                })}
                            />
                        )}
                    </div>
                )}
                {coverUrl === null ? null : (
                    <div className="flex flex-col items-start gap-3">
                        <CoverField url={coverUrl} version={version} />
                        {filmCoverUrl === null ? null : (
                            <Asking
                                button={t('videos_common.form.cover_back')}
                                title={t('videos_common.form.cover_back_title')}
                                description={t(
                                    'videos_common.form.cover_back_text',
                                )}
                                confirmLabel={t(
                                    'videos_common.form.cover_back',
                                )}
                                write={() => ({
                                    method: 'delete',
                                    url: filmCoverUrl,
                                    data: { version },
                                    said: t(
                                        'videos_common.form.cover_back_done',
                                    ),
                                })}
                            />
                        )}
                    </div>
                )}
            </div>
        </VideoCard>
    );
}
