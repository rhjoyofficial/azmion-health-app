// DC-34, one own video (plan-WP-23, 23a): where it stands and what comes next, the film, the words, cover and subtitles, what patients
// will see, the yes for the website, and sending it. What a state does not allow is not there: its address is null.
//
// Every write keeps the page as it is, so a film that is on its way goes on while the words are saved.
import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Checkbox } from '@/kit/forms/checkbox';
import { FieldError } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { Switch } from '@/kit/forms/switch';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { FilmCard } from '@/kit/media/film-card';
import { VideoFilesCard } from '@/kit/media/subtitle-field';
import { Asking } from '@/kit/media/video-asking';
import {
    StaleVideo,
    VideoCard,
    VideoPreviewPlayer,
    VideoStateBadge,
} from '@/kit/media/video-parts';
import { usePromiseTicks } from '@/kit/media/video-promises';
import { useVideoSend } from '@/kit/media/video-send';
import { VideoTextCard, useVideoText } from '@/kit/media/video-text-form';
import type { MyVideoPageProps, SubmitForm } from '@/types/console-videos';

/** A reason of the doctor, as the server takes it. */
const REASON = { minLength: 5, maxLength: 500 };

export default function EditVideo(page: MyVideoPageProps) {
    const { t } = useI18n();
    const { actions, film, state, version } = page;
    const form = useVideoText(version, page.text);

    return (
        <AuthWorkArea
            surface="console"
            title={t('console_videos.one')}
            activeKey="videos"
        >
            <Head title={t('console_videos.one')} />
            <div className="mx-auto flex w-full max-w-[1200px] flex-col gap-5">
                <Link
                    href={actions.back}
                    className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                >
                    <Icon icon={ArrowLeft} size="sm" />
                    {t('console_videos.back')}
                </Link>
                <StaleVideo />
                <Standing page={page} />
                <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_24rem]">
                    <div className="flex min-w-0 flex-col gap-5">
                        <FilmCard
                            film={film}
                            limits={page.limits}
                            version={version}
                            upload={actions.upload}
                            anotherUrl={actions.anotherFilm}
                        />
                        <VideoTextCard
                            form={form}
                            topics={page.topics}
                            saveUrl={actions.save}
                            reopens={
                                state === 'rejected' || state === 'unpublished'
                            }
                        />
                        <VideoFilesCard
                            coverUrl={actions.cover}
                            captionsUrl={actions.captions}
                            version={version}
                            hasCaptions={
                                page.preview === null
                                    ? null
                                    : page.preview.captionsUrl !== null
                            }
                        />
                    </div>
                    <div className="flex min-w-0 flex-col gap-5">
                        {page.preview === null ? null : (
                            <VideoCard title={t('videos_common.form.preview')}>
                                <VideoPreviewPlayer
                                    preview={page.preview}
                                    title={page.text.title}
                                    seconds={film.seconds ?? 0}
                                    language={page.text.language}
                                    backHref={actions.back}
                                />
                            </VideoCard>
                        )}
                        {actions.website === null ? null : (
                            <Website
                                website={page.website}
                                url={actions.website}
                            />
                        )}
                        {page.submit === null ? null : (
                            <SendCard
                                submit={page.submit}
                                film={filmMark(page)}
                                isAllowed={page.website.isAllowed}
                                version={version}
                                hasTyping={form.touched}
                            />
                        )}
                        <MoreActions page={page} />
                    </div>
                </div>
            </div>
        </AuthWorkArea>
    );
}

/** The top of the page: the state in words, what comes next, and what somebody wrote about it. */
function Standing({ page }: { page: MyVideoPageProps }) {
    const { t } = useI18n();
    const format = useFormat();
    const { state, sentBack, takenOff, personShown } = page;
    const isGone = page.film.state === 'gone';
    // The page is not told that the work is paused; a video that could be changed and cannot is the sign of it.
    const isPaused =
        !isGone &&
        page.actions.save === null &&
        state !== 'in_review' &&
        state !== 'published';
    const next = t(
        isGone
            ? 'videos_common.problem.film_gone'
            : isPaused
              ? 'videos_common.problem.doctor_suspended'
              : `console_videos.next.${state}`,
    );
    const dates = [
        state === 'published' && page.publishedAt !== null
            ? t('console_videos.published_at', {
                  date: format.date(page.publishedAt),
              })
            : page.publishedAt !== null
              ? t('console_videos.was_published_at', {
                    date: format.date(page.publishedAt),
                })
              : null,
        page.submittedAt === null
            ? null
            : t('console_videos.sent_at', {
                  date: format.date(page.submittedAt),
              }),
        page.views === null
            ? null
            : t('videos_common.form.views', { count: page.views }),
    ].filter((line) => line !== null);

    return (
        <VideoCard title={page.text.title} focusKey={state}>
            <div className="flex flex-col items-start gap-2">
                <VideoStateBadge state={state} />
                <p className="text-body text-text-primary">{next}</p>
                {dates.length === 0 ? null : (
                    <p className="text-small text-text-secondary">
                        {dates.join(' · ')}
                    </p>
                )}
            </div>
            {page.isHiddenWithDoctor ? (
                <Alert tone="warning" title={t('console_videos.hidden')} />
            ) : null}
            {personShown === null ? null : (
                <Alert tone="danger" title={t('console_videos.person_shown')}>
                    {personShown.reason === null ? null : (
                        <Said>{personShown.reason}</Said>
                    )}
                </Alert>
            )}
            {sentBack === null ? null : (
                <Alert tone="warning" title={t('console_videos.sent_back')}>
                    <Said>{sentBack.note}</Said>
                </Alert>
            )}
            {takenOff === null ? null : (
                <Alert
                    tone={takenOff.by === 'me' ? 'info' : 'warning'}
                    title={t(`console_videos.taken_off.${takenOff.by}`, {
                        date: format.date(takenOff.at),
                    })}
                >
                    <Said>{takenOff.reason}</Said>
                </Alert>
            )}
        </VideoCard>
    );
}

/** What a person wrote, with its own line breaks. */
function Said({ children }: { children: string }) {
    return <p className="break-words whitespace-pre-line">{children}</p>;
}

function Website({
    website,
    url,
}: {
    website: MyVideoPageProps['website'];
    url: string;
}) {
    const { t } = useI18n();
    const { send, busy, errors, setErrors } = useVideoSend();
    const [isAsking, setAsking] = useState(false);
    const set = (isAllowed: boolean) =>
        send(
            { method: 'put', url, data: { allowed: isAllowed } },
            {
                onDone: () => setAsking(false),
                onStale: () => setAsking(false),
            },
        );

    return (
        <VideoCard
            title={t('console_videos.website')}
            description={t('console_videos.website_text')}
        >
            {isAsking ? null : <OtherErrors errors={errors} fields={[]} />}
            <Switch
                label={t('console_videos.website_switch')}
                hint={t(
                    website.isPublicNow
                        ? 'console_videos.website_now'
                        : 'console_videos.website_not_now',
                )}
                checked={website.isAllowed}
                onCheckedChange={(isAllowed) => {
                    if (!isAllowed && website.isPublicNow) {
                        setErrors({});
                        setAsking(true);
                    } else {
                        set(isAllowed);
                    }
                }}
            />
            {website.needsCaptions ? (
                <Alert
                    tone="info"
                    title={t('console_videos.website_captions')}
                />
            ) : null}
            <ConfirmDialog
                open={isAsking}
                onOpenChange={setAsking}
                title={t('console_videos.website_off.title')}
                description={t('console_videos.website_off.text')}
                confirmLabel={t('console_videos.website_off.confirm')}
                busy={busy !== null}
                onConfirm={() => set(false)}
            >
                <OtherErrors errors={errors} fields={[]} />
            </ConfirmDialog>
        </VideoCard>
    );
}

/** Tells one film from the next: the page gets no number of a film, but its length and the sizes of its two versions. */
function filmMark({ film, preview }: MyVideoPageProps): string {
    return [film.seconds, preview?.bytes.standard, preview?.bytes.lowData].join(
        ' ',
    );
}

function SendCard({
    submit,
    film,
    isAllowed,
    version,
    hasTyping,
}: {
    submit: SubmitForm;
    /** Which film it is about: another one, or other words, needs new ticks. */
    film: string;
    isAllowed: boolean;
    version: string;
    /** Words on this page that the server does not have yet. */
    hasTyping: boolean;
}) {
    const { t } = useI18n();
    const { send, busy, errors, setErrors } = useVideoSend();
    const { url } = usePage();
    const { given, tick, clear } = usePromiseTicks(
        `${submit.wordingVersion} ${film}`,
    );
    const errorId = errors.promises ? 'promises-error' : undefined;

    return (
        <VideoCard title={t('console_videos.send')}>
            <form
                noValidate
                className="flex flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    const missing = submit.promises.find(
                        ({ key }) => !given[key],
                    );

                    if (missing !== undefined) {
                        setErrors({
                            promises: t(
                                'videos_common.problem.promises_missing',
                            ),
                        });
                        document
                            .getElementById(`promise-${missing.key}`)
                            ?.focus();

                        return;
                    }

                    if (hasTyping) {
                        return;
                    }

                    send(
                        {
                            method: 'post',
                            url: submit.url,
                            data: {
                                // Every one of them is ticked here.
                                promises: given,
                                wording_version: submit.wordingVersion,
                                public_allowed: isAllowed,
                                version,
                            },
                            withKey: true,
                            doneAt: url.split('?')[0]!,
                            said: t('console_videos.sent'),
                        },
                        // Every send is promised anew, also after a refusal.
                        { onEnd: clear },
                    );
                }}
            >
                <OtherErrors errors={errors} fields={['promises']} />
                <fieldset
                    aria-describedby={errorId}
                    className="flex flex-col gap-2"
                >
                    <legend className="text-body text-text-secondary">
                        {t('console_videos.send_text')}
                    </legend>
                    {submit.promises.map(({ key, text }) => (
                        <Checkbox
                            key={key}
                            id={`promise-${key}`}
                            label={text}
                            checked={given[key] === true}
                            onCheckedChange={(checked) =>
                                tick(key, checked === true)
                            }
                        />
                    ))}
                    <FieldError id="promises-error">
                        {errors.promises}
                    </FieldError>
                </fieldset>
                {hasTyping ? (
                    <Alert
                        tone="warning"
                        title={t('console_videos.send_typed')}
                    />
                ) : null}
                <p className="text-small text-text-secondary">
                    {t(
                        submit.needsApproval
                            ? 'console_videos.send_approval'
                            : 'videos_common.may_be_checked',
                    )}
                </p>
                <Button
                    type="submit"
                    loading={busy !== null}
                    className="self-start"
                >
                    {t('console_videos.send_button')}
                </Button>
            </form>
        </VideoCard>
    );
}

/** Take back, take off, delete: whichever this state has. */
function MoreActions({ page }: { page: MyVideoPageProps }) {
    const { t } = useI18n();
    const { takeBack, withdraw, remove } = page.actions;
    const { send, busy, errors } = useVideoSend();

    if (takeBack === null && withdraw === null && remove === null) {
        return null;
    }

    return (
        <VideoCard title={t('console_videos.more')}>
            {takeBack === null ? null : (
                <div className="flex flex-col items-start gap-3">
                    <OtherErrors errors={errors} fields={[]} />
                    <p className="text-body text-text-secondary">
                        {t('console_videos.take_back_text')}
                    </p>
                    <Button
                        variant="secondary"
                        loading={busy !== null}
                        onClick={() =>
                            send({
                                method: 'post',
                                url: takeBack,
                                said: t('console_videos.taken_back'),
                            })
                        }
                    >
                        {t('console_videos.take_back')}
                    </Button>
                </div>
            )}
            {withdraw === null ? null : (
                <Asking
                    button={t('console_videos.withdraw')}
                    title={t('console_videos.withdraw_title')}
                    description={t('console_videos.withdraw_text')}
                    confirmLabel={t('console_videos.withdraw')}
                    reasonRequired={{
                        ...REASON,
                        label: t('console_videos.withdraw_reason'),
                    }}
                    write={(reason) => ({
                        method: 'post',
                        url: withdraw,
                        data: { reason },
                        said: t('console_videos.withdrawn'),
                    })}
                />
            )}
            {remove === null ? null : (
                <Asking
                    button={t('videos_common.form.remove')}
                    title={t('videos_common.form.remove_title')}
                    description={t('videos_common.form.remove_text')}
                    confirmLabel={t('videos_common.form.remove_confirm')}
                    write={() => ({
                        method: 'delete',
                        url: remove,
                        data: { version: page.version },
                        said: t('videos_common.form.removed'),
                    })}
                />
            )}
        </VideoCard>
    );
}
