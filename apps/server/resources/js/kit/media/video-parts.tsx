// Small parts of the video pages of doctors and staff (plan-WP-23, 23a): the badge of a state, the picture of a row, a card, the
// line about a page that was changed meanwhile, and the preview. The public pages do not load this file.
import { usePage } from '@inertiajs/react';
import {
    Check,
    CirclePlay,
    Clock,
    EyeOff,
    Film,
    LoaderCircle,
    Minus,
    Pencil,
    TriangleAlert,
    Undo2,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useId, useRef } from 'react';
import type { ReactNode } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import type {
    VideoLanguage,
    VideoPlay,
    VideoPreview,
    VideoState,
} from '@/types/console-videos';
import { clockText } from './media-text';
import { PlayRefused, VideoPlayer } from './video-player';
import type { PlayAddresses } from './video-player';

export const VIDEO_STATES: readonly VideoState[] = [
    'draft',
    'processing',
    'failed',
    'ready',
    'in_review',
    'rejected',
    'published',
    'unpublished',
];

const LOOK: Record<VideoState, [BadgeTone, LucideIcon]> = {
    draft: ['neutral', Pencil],
    processing: ['info', LoaderCircle],
    failed: ['danger', TriangleAlert],
    ready: ['primary', CirclePlay],
    in_review: ['warning', Clock],
    rejected: ['danger', Undo2],
    published: ['success', Check],
    unpublished: ['neutral', EyeOff],
};

export function VideoStateBadge({
    state,
    words,
}: {
    state: VideoState;
    /** Staff read a state in other words than the doctor. */
    words?: string;
}) {
    const { t } = useI18n();
    const [tone, icon] = LOOK[state];

    return (
        <Badge tone={tone} icon={icon}>
            {words ?? t(`videos_common.state.${state}`)}
        </Badge>
    );
}

/** How often it was watched. Before it was ever published that is no number: a mark, and words for whoever listens. */
export function VideoViews({ views }: { views: number | null }) {
    const { t } = useI18n();
    const { number } = useFormat();

    return views === null ? (
        <>
            <Icon icon={Minus} size="sm" className="inline" />
            <span className="sr-only">
                {t('videos_common.form.views_none')}
            </span>
        </>
    ) : (
        number(views)
    );
}

/** The small picture of a row. It says nothing the row does not say, so it is not read out. */
export function VideoThumb({ coverUrl }: { coverUrl: string | null }) {
    return (
        <span
            aria-hidden
            className="flex aspect-video w-24 shrink-0 items-center justify-center overflow-hidden rounded-md bg-surface-sunken text-icon-default"
        >
            {coverUrl === null ? (
                <Icon icon={Film} />
            ) : (
                <img
                    src={coverUrl}
                    alt=""
                    loading="lazy"
                    decoding="async"
                    className="size-full object-cover"
                />
            )}
        </span>
    );
}

/** "Diabetes · Bangla · 3:04", without the parts nobody may read yet. */
export function VideoFacts({
    topic,
    language,
    seconds,
}: {
    topic: string | null;
    language: VideoLanguage | null;
    seconds: number | null;
}) {
    const { t, digits } = useI18n();
    const facts = [
        topic,
        language === null ? null : t(`videos_common.form.in.${language}`),
        seconds === null ? null : clockText(seconds, digits),
    ].filter((fact) => fact !== null);

    return facts.length === 0 ? null : (
        <span className="text-small font-normal text-text-secondary">
            {facts.join(' · ')}
        </span>
    );
}

/** A card of a video page. `focusKey`: the focus goes to the heading when it changes, so nobody is left on a button that is gone. */
export function VideoCard({
    title,
    description,
    focusKey,
    className,
    children,
}: {
    title: string;
    description?: ReactNode;
    focusKey?: string;
    className?: string;
    children?: ReactNode;
}) {
    const id = useId();
    const heading = useRef<HTMLHeadingElement>(null);
    const seen = useRef(focusKey);

    useEffect(() => {
        if (seen.current !== focusKey) {
            seen.current = focusKey;
            heading.current?.focus();
        }
    }, [focusKey]);

    return (
        <section
            aria-labelledby={id}
            className={cn(
                'flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4',
                className,
            )}
        >
            <div className="flex flex-col gap-1">
                <h2
                    id={id}
                    ref={heading}
                    tabIndex={-1}
                    className="text-h2 break-words text-text-primary outline-none"
                >
                    {title}
                </h2>
                {description ? (
                    <p className="text-body text-text-secondary">
                        {description}
                    </p>
                ) : null}
            </div>
            {children}
        </section>
    );
}

/** A write from an older page was refused, and this page is the fresh one. It takes the focus: the button may be far below. */
export function StaleVideo() {
    const { errors } = usePage().props as {
        errors?: Record<string, string>;
    };
    const words = errors?.stale_write;
    const box = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (words !== undefined) {
            box.current?.focus();
        }
    }, [errors, words]);

    return words === undefined ? null : (
        <div ref={box} tabIndex={-1} className="outline-none">
            <Alert tone="warning" title={words} announce />
        </div>
    );
}

/** The two addresses, asked for at every press: they live for minutes only. */
async function askToPlay(url: string): Promise<PlayAddresses> {
    const answer = await requestJson<VideoPlay>(url);

    if (!answer.ok) {
        throw new PlayRefused(answer.status);
    }

    return answer.data;
}

export function VideoPreviewPlayer({
    preview,
    title,
    seconds,
    language,
    backHref,
}: {
    preview: VideoPreview;
    title: string;
    seconds: number;
    language: VideoLanguage;
    /** The list, for a film that is gone by the time of the press. */
    backHref: string;
}) {
    return (
        <VideoPlayer
            // New subtitles start the player again: a browser keeps the old ones for a film that is open.
            key={`${preview.play} ${preview.captionsUrl}`}
            title={title}
            seconds={seconds}
            poster={preview.coverUrl}
            bytes={preview.bytes}
            captions={
                preview.captionsUrl === null
                    ? undefined
                    : { src: preview.captionsUrl, language }
            }
            onAsk={() => askToPlay(preview.play)}
            allHref={backHref}
        />
    );
}
