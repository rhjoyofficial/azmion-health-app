// What the video pages of the staff share (plan-WP-23, 23a): the name of a doctor, the rounds of the approval, and the question
// before staff take a video off, send it back or say that a person is shown who may not be shown (decision 31).
import type { Page } from '@inertiajs/core';
import { Link } from '@inertiajs/react';
import { useId, useRef, useState } from 'react';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { VideoStateBadge } from '@/kit/media/video-parts';
import type {
    LibraryVideoPageProps,
    OtherVideo,
    ReviewRound,
    VideoPublisher,
} from '@/types/admin-videos';
import type { VideoState } from '@/types/console-videos';

export const fullName = ({
    title,
    name,
}: {
    title: string | null;
    name: string;
}) => (title === null ? name : `${title} ${name}`);

/** Where a video stands, in the words of the staff: they send nothing, and a company video waits for its film only. */
export function StaffStateBadge({
    state,
    publisher,
}: {
    state: VideoState;
    publisher: VideoPublisher;
}) {
    const { t } = useI18n();

    return (
        <VideoStateBadge
            state={state}
            words={t(
                state === 'draft' && publisher.kind === 'company'
                    ? 'admin_videos.state.company_draft'
                    : `admin_videos.state.${state}`,
            )}
        />
    );
}

export function OtherVideoLink({ other }: { other: OtherVideo }) {
    const { t } = useI18n();

    return (
        <Link
            href={other.href}
            className="inline-flex min-h-touch items-center break-words text-text-link underline underline-offset-4"
        >
            {other.title ?? t('admin_videos.same_film.no_title')}
        </Link>
    );
}

/** The other videos in which people can watch the same film: nothing takes them off by itself. */
export function StillLive({ videos }: { videos: OtherVideo[] }) {
    const { t } = useI18n();

    return videos.length === 0 ? null : (
        <Alert tone="danger" title={t('admin_videos.still_live')}>
            <p>{t('admin_videos.still_live_text')}</p>
            <ul className="flex list-disc flex-col gap-1 ps-5">
                {videos.map((other) => (
                    <li key={other.href}>
                        <OtherVideoLink other={other} />
                    </li>
                ))}
            </ul>
        </Alert>
    );
}

/** After the mark. "Nobody can play it" is true only when no other video has the film. */
export function useSaidAfterMark(): (page: Page) => string {
    const { t } = useI18n();

    return ({ props }) => {
        const { personShown } = props as Partial<LibraryVideoPageProps>;

        return t(
            personShown?.stillLive.length
                ? 'admin_videos.person_shown_twin'
                : 'videos_common.person_shown_done',
        );
    };
}

const REASON = { min: 5, max: 500 };
/** A second press that comes this soon belongs to the question before. */
const TOO_SOON_MS = 400;

/** The film that is in the video now was taken off this very video before. */
export function SameFilmHere({ at }: { at: string | null }) {
    const { t } = useI18n();
    const format = useFormat();

    return at === null ? null : (
        <Alert
            tone="warning"
            title={t('admin_videos.same_film_here', { date: format.date(at) })}
        />
    );
}

export function Rounds({ rounds }: { rounds: ReviewRound[] }) {
    const { t } = useI18n();
    const format = useFormat();

    return rounds.length === 0 ? (
        <p className="text-body text-text-secondary">
            {t('admin_videos.rounds_none')}
        </p>
    ) : (
        <ol className="flex flex-col gap-4">
            {rounds.map((round) => (
                <li
                    key={round.at}
                    className="flex flex-col items-start gap-1 text-body text-text-primary"
                >
                    <Badge
                        tone={
                            round.decision === 'approved' ? 'success' : 'danger'
                        }
                    >
                        {t(`admin_videos.round.${round.decision}`)}
                    </Badge>
                    <span className="text-small text-text-secondary">
                        {round.by === null
                            ? format.date(round.at)
                            : t('admin_videos.round_by', {
                                  name: round.by,
                                  date: format.date(round.at),
                              })}
                    </span>
                    {round.isSameFilm ? (
                        <span className="text-small text-text-secondary">
                            {t('admin_videos.round_same_film')}
                        </span>
                    ) : null}
                    {round.note === null ? null : (
                        <span className="break-words whitespace-pre-line">
                            {round.note}
                        </span>
                    )}
                </li>
            ))}
        </ol>
    );
}

/**
 * Mount it to open it. A tick on "a person is shown" removes the film for good, so it is asked once more, on top of this question:
 * "Back" leads here again with the text still there.
 */
export function ReasonQuestion({
    title,
    description,
    label,
    confirmLabel,
    isNote = false,
    isRead,
    marks,
    busy,
    errors,
    onSend,
    onClose,
}: {
    title: string;
    description?: string;
    label: string;
    confirmLabel: string;
    /** The note of a video that is sent back: any words will do. */
    isNote?: boolean;
    /** A doctor reads the text; a company video has nobody who does. */
    isRead: boolean;
    /** `ask`: with a tick. `always`: this question is about nothing else. */
    marks: 'ask' | 'always' | 'never';
    busy: boolean;
    errors: Record<string, string>;
    onSend: (text: string, isPersonShown: boolean) => void;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const id = `reason-${useId()}`;
    const [text, setText] = useState('');
    const [isTicked, setTicked] = useState(false);
    const [isSure, setAskingSure] = useState(false);
    const [problem, setProblem] = useState<string>();
    const askedAt = useRef(0);
    const isMarked = marks === 'always' || (marks === 'ask' && isTicked);
    const [seen, setSeen] = useState(errors);

    // What the server refused stands beside the text, so the last question makes room for it.
    if (seen !== errors) {
        setSeen(errors);

        if (Object.keys(errors).length > 0) {
            setAskingSure(false);
        }
    }

    const next = () => {
        const { length } = text.trim();

        if (length < (isNote ? 1 : REASON.min)) {
            setProblem(
                isNote
                    ? t('videos_common.problem.note_missing')
                    : t('admin_videos.reason_error', REASON),
            );
            document.getElementById(id)?.focus();

            return;
        }

        setProblem(undefined);

        if (isMarked) {
            askedAt.current = Date.now();
            setAskingSure(true);
        } else {
            onSend(text.trim(), false);
        }
    };

    return (
        <>
            <ConfirmDialog
                open
                onOpenChange={(open) => {
                    if (!open) {
                        onClose();
                    }
                }}
                tone="danger"
                title={title}
                description={description}
                confirmLabel={confirmLabel}
                busy={busy && !isSure}
                onConfirm={next}
            >
                <OtherErrors errors={errors} fields={['reason', 'note']} />
                <FormField
                    id={id}
                    label={label}
                    hint={isRead ? t('videos_common.doctor_reads') : undefined}
                    error={problem ?? errors.reason ?? errors.note}
                    required
                    disabled={busy}
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={4}
                            maxLength={REASON.max}
                            value={text}
                            onChange={(event) => setText(event.target.value)}
                        />
                    )}
                </FormField>
                {marks === 'ask' ? (
                    <Checkbox
                        label={t('videos_common.person_shown')}
                        checked={isTicked}
                        disabled={busy}
                        onCheckedChange={(checked) =>
                            setTicked(checked === true)
                        }
                    />
                ) : null}
                {marks === 'always' ? (
                    <p>{t('videos_common.person_shown')}</p>
                ) : null}
            </ConfirmDialog>
            <ConfirmDialog
                open={isSure}
                onOpenChange={setAskingSure}
                tone="danger"
                title={t('admin_videos.sure_title')}
                description={t('admin_videos.sure_text')}
                confirmLabel={t('admin_videos.sure_confirm')}
                cancelLabel={t('admin_videos.sure_back')}
                busy={busy}
                onConfirm={() => {
                    if (Date.now() - askedAt.current >= TOO_SOON_MS) {
                        onSend(text.trim(), true);
                    }
                }}
            />
        </>
    );
}
