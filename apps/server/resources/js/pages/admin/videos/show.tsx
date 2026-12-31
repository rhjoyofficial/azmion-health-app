// AD-68, one health video as the staff see it (plan-WP-23, 23a): whose it is, where it stands, what hangs, what was decided. A
// company video has its forms here; a doctor's video is only read, and before it was sent there is nothing to read (decision 32).
// What this reader may not do or see arrives as null.
import { Link } from '@inertiajs/react';
import { History } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { Checkbox } from '@/kit/forms/checkbox';
import { OtherErrors } from '@/kit/forms/other-errors';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import { FilmCard } from '@/kit/media/film-card';
import { VideoFilesCard } from '@/kit/media/subtitle-field';
import { Asking } from '@/kit/media/video-asking';
import {
    StaleVideo,
    VideoCard,
    VideoPreviewPlayer,
} from '@/kit/media/video-parts';
import { usePromiseTicks } from '@/kit/media/video-promises';
import { useVideoSend } from '@/kit/media/video-send';
import { VideoTextCard, useVideoText } from '@/kit/media/video-text-form';
import { WriteLine, useNow } from '@/kit/media/write-line';
import type { LibraryVideoPageProps } from '@/types/admin-videos';
import type { VideoText } from '@/types/console-videos';
import {
    OtherVideoLink,
    ReasonQuestion,
    Rounds,
    SameFilmHere,
    StaffStateBadge,
    StillLive,
    fullName,
    useSaidAfterMark,
} from './parts';

/** The server tries three times by itself (plan-WP-23 decision 7). */
const MAX_TRIES = 3;

/** For a video whose words this reader does not get: there is no form to type in. */
const NO_TEXT: VideoText = {
    title: '',
    description: null,
    topicId: '',
    language: 'bn',
    hasSpeech: false,
};

export default function ShowVideo(page: LibraryVideoPageProps) {
    const { t } = useI18n();
    const { actions, film, preview, text, version } = page;
    const isGone = film.state === 'gone';
    const form = useVideoText(version, text ?? NO_TEXT);

    return (
        <AdminPage
            title={t('admin_videos.one')}
            back={{ href: actions.back, label: t('admin_videos.back') }}
            actions={
                actions.history === null ? undefined : (
                    <Button variant="secondary" icon={History} asChild>
                        <Link href={actions.history}>
                            {t('admin_videos.history')}
                        </Link>
                    </Button>
                )
            }
        >
            <WriteLine hasTyping={form.touched && actions.save !== null}>
                <StaleVideo />
                <Standing page={page} />
                <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_24rem]">
                    <div className="flex min-w-0 flex-col gap-6">
                        <Film page={page} />
                        {text === null ? null : (
                            <VideoTextCard
                                form={form}
                                stored={text}
                                topics={page.topics}
                                saveUrl={actions.save}
                            />
                        )}
                        <VideoFilesCard
                            coverUrl={actions.cover}
                            captionsUrl={actions.captions}
                            filmCoverUrl={actions.filmCover}
                            removeCaptionsUrl={actions.removeCaptions}
                            isPublic={page.isPublic}
                            version={version}
                            hasCaptions={
                                preview === null
                                    ? null
                                    : preview.captionsUrl !== null
                            }
                        />
                    </div>
                    <div className="flex min-w-0 flex-col gap-6">
                        {preview === null || text === null ? (
                            text === null ||
                            isGone ||
                            film.state !== 'there' ? null : (
                                <VideoCard
                                    title={t('videos_common.form.preview')}
                                    description={t('admin_videos.no_preview')}
                                />
                            )
                        ) : (
                            <VideoCard title={t('videos_common.form.preview')}>
                                <VideoPreviewPlayer
                                    preview={preview}
                                    title={text.title}
                                    seconds={film.seconds ?? 0}
                                    language={text.language}
                                    backHref={actions.back}
                                />
                            </VideoCard>
                        )}
                        {page.rounds === null || text === null ? null : (
                            <VideoCard title={t('admin_videos.rounds')}>
                                <Rounds rounds={page.rounds} />
                            </VideoCard>
                        )}
                    </div>
                </div>
            </WriteLine>
        </AdminPage>
    );
}

/** The film. For a company film the three statements are ticked before the first byte goes: it is published by itself. */
function Film({ page }: { page: LibraryVideoPageProps }) {
    const { t } = useI18n();
    const { actions, film } = page;
    const { promises } = actions;
    const { given, tick, clear } = usePromiseTicks(
        `${promises?.wordingVersion} ${film.state}`,
    );
    // The server wants the promises of an open upload once more.
    const [isAskedAgain, setAskedAgain] = useState(false);
    // An upload that is open was ticked for already, by the person whose it is, unless nothing of it is there: then it can still
    // become another film.
    const isTickedFor =
        film.state === 'uploading' &&
        film.uploaded?.isOwn === true &&
        film.uploaded.bytes > 0 &&
        !isAskedAgain;

    return (
        <FilmCard
            film={film}
            failedBecause={page.failedBecauseForStaff}
            limits={page.limits}
            version={page.version}
            upload={actions.upload}
            promises={
                promises === null
                    ? undefined
                    : {
                          wordingVersion: promises.wordingVersion,
                          given: Object.fromEntries(
                              promises.items.map(({ key }) => [
                                  key,
                                  given[key] === true,
                              ]),
                          ),
                      }
            }
            anotherUrl={actions.anotherFilm}
            onNextFilm={() => {
                clear();
                setAskedAgain(false);
            }}
            onPromisesNeeded={() => {
                clear();
                setAskedAgain(true);
            }}
        >
            {promises === null ? null : (
                <>
                    {isTickedFor ? null : (
                        <fieldset className="flex flex-col gap-2">
                            <legend className="text-body text-text-secondary">
                                {t('admin_videos.promises')}
                            </legend>
                            {promises.items.map(({ key, text }) => (
                                <Checkbox
                                    key={key}
                                    label={text}
                                    checked={given[key] === true}
                                    onCheckedChange={(checked) =>
                                        tick(key, checked === true)
                                    }
                                />
                            ))}
                        </fieldset>
                    )}
                    <p className="text-small text-text-secondary">
                        {t('admin_videos.at_once')}
                    </p>
                </>
            )}
        </FilmCard>
    );
}

/** The top of the page: the state in words, whose it is, what was decided, and what can be done about it. */
function Standing({ page }: { page: LibraryVideoPageProps }) {
    const { t } = useI18n();
    const format = useFormat();
    const { film, personShown, publisher, state, stuck, takenOff, text } = page;
    const isDoctors = publisher.kind === 'doctor';
    const isNotSent = isDoctors && text === null && film.state !== 'gone';
    // Whoever decides gets the rounds, and only they read why a doctor's video was taken off.
    const hidesReasons = isDoctors && page.rounds === null;
    const lines = [
        page.submittedAt === null
            ? null
            : t('admin_videos.sent_at', {
                  date: format.date(page.submittedAt),
              }),
        page.publishedAt === null
            ? null
            : t('admin_videos.published_at', {
                  date: format.date(page.publishedAt),
              }),
        page.views === null
            ? null
            : t('videos_common.form.views', { count: page.views }),
        state === 'published'
            ? t(
                  page.isPublic
                      ? 'admin_videos.website_yes'
                      : 'admin_videos.website_no',
              )
            : null,
    ].filter((line) => line !== null);

    return (
        <VideoCard
            title={text?.title ?? t('admin_videos.state.draft')}
            focusKey={state}
        >
            <div className="flex flex-col items-start gap-2">
                <StaffStateBadge state={state} publisher={publisher} />
                <p className="flex flex-wrap gap-x-3 text-body text-text-primary">
                    {isDoctors ? (
                        <>
                            <span>{fullName(publisher)}</span>
                            <span className="text-text-secondary">
                                {t('admin_videos.bmdc', {
                                    number: publisher.bmdcNumber,
                                })}
                            </span>
                        </>
                    ) : (
                        t('admin_videos.company')
                    )}
                </p>
                {lines.length === 0 ? null : (
                    <p className="text-small text-text-secondary">
                        {lines.join(' · ')}
                    </p>
                )}
            </div>
            {isNotSent ? (
                <Alert tone="info" title={t('admin_videos.not_sent')}>
                    {state === 'ready' ? (
                        <p>{t('admin_videos.doctors_turn')}</p>
                    ) : null}
                </Alert>
            ) : null}
            {isDoctors && !publisher.isListed ? (
                <Alert tone="warning" title={t('admin_videos.not_listed')} />
            ) : null}
            {stuck === null ? null : (
                <Alert
                    tone="danger"
                    title={t('admin_videos.stuck', {
                        minutes: format.number(stuck.minutes),
                    })}
                >
                    <p>
                        {t('admin_videos.stuck_text', {
                            attempt: format.number(stuck.attempt),
                            max: format.number(MAX_TRIES),
                        })}
                    </p>
                </Alert>
            )}
            {personShown === null ? null : (
                <Alert
                    tone="danger"
                    title={t('admin_videos.person_shown', {
                        date: format.date(personShown.at),
                    })}
                >
                    <Why reason={personShown.reason} isHidden={hidesReasons} />
                </Alert>
            )}
            <StillLive videos={personShown?.stillLive ?? []} />
            <SameFilmHere at={page.sameFilmTakenOffAt} />
            {page.sameFilm.length === 0 ? null : (
                <Alert tone="warning" title={t('admin_videos.same_film')}>
                    <ul className="flex list-disc flex-col gap-1 ps-5">
                        {page.sameFilm.map((other) => (
                            <li key={other.href}>
                                <span>
                                    {t(`admin_videos.same_film.${other.what}`)}
                                </span>{' '}
                                <OtherVideoLink other={other} />
                            </li>
                        ))}
                    </ul>
                </Alert>
            )}
            {takenOff === null ? null : (
                <Alert
                    tone="warning"
                    title={
                        takenOff.by === null
                            ? t('admin_videos.taken_off', {
                                  date: format.date(takenOff.at),
                              })
                            : t('admin_videos.taken_off_by', {
                                  name: takenOff.by,
                                  date: format.date(takenOff.at),
                              })
                    }
                >
                    <Why reason={takenOff.reason} isHidden={hidesReasons} />
                </Alert>
            )}
            <WebsiteSwitch page={page} />
            <Deeds page={page} />
        </VideoCard>
    );
}

/** The public website. What is missing is said before the press; the server asks again. */
function WebsiteSwitch({ page }: { page: LibraryVideoPageProps }) {
    const { t } = useI18n();
    const { send, busy, errors } = useVideoSend();
    const { actions, isPublic, websiteLacks } = page;

    if (actions.website === null) {
        return null;
    }

    return (
        <div className="flex flex-col items-start gap-2">
            <OtherErrors errors={errors} fields={[]} />
            {isPublic
                ? null
                : websiteLacks.map((what) => (
                      <p key={what} className="text-body text-text-secondary">
                          {t(`admin_videos.website_lacks.${what}`)}
                      </p>
                  ))}
            {!isPublic && websiteLacks.length > 0 ? null : (
                <Button
                    variant="secondary"
                    loading={busy !== null}
                    onClick={() =>
                        send({
                            method: 'put',
                            url: actions.website!,
                            data: { is_public: !isPublic },
                            said: t(
                                isPublic
                                    ? 'admin_videos.website_off_done'
                                    : 'admin_videos.website_on_done',
                            ),
                        })
                    }
                >
                    {t(
                        isPublic
                            ? 'admin_videos.website_off'
                            : 'admin_videos.website_on',
                    )}
                </Button>
            )}
        </div>
    );
}

function Why({
    reason,
    isHidden,
}: {
    reason: string | null;
    isHidden: boolean;
}) {
    const { t } = useI18n();

    if (reason !== null) {
        return <p className="break-words whitespace-pre-line">{reason}</p>;
    }

    return isHidden ? <p>{t('admin_videos.reason_hidden')}</p> : null;
}

function Deeds({ page }: { page: LibraryVideoPageProps }) {
    const { t } = useI18n();
    const { actions, version } = page;
    const saidAfterMark = useSaidAfterMark();
    const isDoctors = page.publisher.kind === 'doctor';
    const { send, busy, errors, setErrors } = useVideoSend();
    const now = useNow(page);
    /** The data of a press whose turn has come, unless its button is gone by then. */
    const still =
        (
            deed: 'tryAgain' | 'publishAgain' | 'unpublish' | 'markPersonShown',
            data: (version: string) => Record<string, unknown> = () => ({}),
        ) =>
        () =>
            now().actions[deed] === null ? 'gone' : data(now().version);
    const [asking, setAsking] = useState<'unpublish' | 'mark' | null>(null);
    const close = () => {
        setAsking(null);
        setErrors({});
    };

    if (
        [
            actions.review,
            actions.tryAgain,
            actions.giveUp,
            actions.unpublish,
            actions.markPersonShown,
            actions.publishAgain,
            actions.remove,
        ].every((url) => url === null)
    ) {
        return null;
    }

    return (
        <>
            {asking === null ? (
                <OtherErrors errors={errors} fields={[]} />
            ) : null}
            <div className="flex flex-wrap gap-3">
                {actions.review === null ? null : (
                    <Button asChild>
                        <Link href={actions.review}>
                            {t('admin_videos.to_review')}
                        </Link>
                    </Button>
                )}
                {actions.tryAgain === null ? null : (
                    <Button
                        variant="secondary"
                        loading={busy === 'try_again'}
                        onClick={() =>
                            send({
                                name: 'try_again',
                                method: 'post',
                                url: actions.tryAgain!,
                                data: still('tryAgain'),
                                said: t('videos_common.tried_again_done'),
                            })
                        }
                    >
                        {t('admin_videos.try_again')}
                    </Button>
                )}
                {actions.giveUp === null ? null : (
                    <Asking
                        button={t('admin_videos.give_up')}
                        title={t('admin_videos.give_up_title')}
                        description={t('admin_videos.give_up_text')}
                        confirmLabel={t('admin_videos.give_up')}
                        write={() => ({
                            method: 'post',
                            url: actions.giveUp!,
                            said: t('videos_common.given_up_done'),
                        })}
                    />
                )}
                {actions.publishAgain === null ? null : (
                    <Button
                        variant="secondary"
                        loading={busy === 'publish_again'}
                        onClick={() =>
                            send({
                                name: 'publish_again',
                                method: 'post',
                                url: actions.publishAgain!,
                                data: still('publishAgain'),
                                said: t('admin_videos.published_again'),
                            })
                        }
                    >
                        {t('admin_videos.publish_again')}
                    </Button>
                )}
                {actions.unpublish === null ? null : (
                    <Button
                        variant="secondary"
                        onClick={() => setAsking('unpublish')}
                    >
                        {t('admin_videos.unpublish')}
                    </Button>
                )}
                {actions.markPersonShown === null ? null : (
                    <Button
                        variant="secondary"
                        onClick={() => setAsking('mark')}
                    >
                        {t('admin_videos.mark')}
                    </Button>
                )}
                {actions.remove === null ? null : (
                    <Asking
                        button={t('videos_common.form.remove')}
                        title={t('videos_common.form.remove_title')}
                        description={t('videos_common.form.remove_text')}
                        confirmLabel={t('videos_common.form.remove_confirm')}
                        write={() => ({
                            method: 'delete',
                            url: actions.remove!,
                            data: { version },
                            said: t('videos_common.form.removed'),
                        })}
                    />
                )}
            </div>
            {asking === 'unpublish' && actions.unpublish !== null ? (
                <ReasonQuestion
                    title={t('admin_videos.unpublish_title')}
                    description={t('admin_videos.unpublish_text')}
                    label={t('admin_videos.reason')}
                    confirmLabel={t('admin_videos.unpublish')}
                    isRead={isDoctors}
                    marks="ask"
                    busy={busy !== null}
                    errors={errors}
                    onClose={close}
                    onSend={(reason, isPersonShown) =>
                        send(
                            {
                                method: 'post',
                                url: actions.unpublish!,
                                data: still('unpublish', () => ({
                                    reason,
                                    person_shown: isPersonShown,
                                })),
                                said: isPersonShown
                                    ? saidAfterMark
                                    : t('admin_videos.unpublished'),
                            },
                            { onDone: close, onStale: close },
                        )
                    }
                />
            ) : null}
            {asking === 'mark' && actions.markPersonShown !== null ? (
                <ReasonQuestion
                    title={t('admin_videos.mark_title')}
                    label={t('admin_videos.reason')}
                    confirmLabel={t('admin_videos.mark')}
                    isRead={isDoctors}
                    marks="always"
                    busy={busy !== null}
                    errors={errors}
                    onClose={close}
                    onSend={(reason) =>
                        send(
                            {
                                method: 'post',
                                url: actions.markPersonShown!,
                                data: still('markPersonShown', (version) => ({
                                    reason,
                                    version,
                                })),
                                said: saidAfterMark,
                            },
                            { onDone: close, onStale: close },
                        )
                    }
                />
            ) : null}
        </>
    );
}
