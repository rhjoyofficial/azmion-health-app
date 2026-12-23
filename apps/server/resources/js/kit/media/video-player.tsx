// The player of a health video (plan-WP-10 decision 24a): the browser's own <video> on one MP4 file, with no
// library. Nothing is fetched before the press; the press asks the page for addresses (`onAsk`), which
// live for minutes only. When a piece is refused, the element never says why, so the player asks the same
// address for two bytes itself and reads the status.
import { Link } from '@inertiajs/react';
import { Play } from 'lucide-react';
import {
    useEffect,
    useEffectEvent,
    useRef,
    useState,
    useSyncExternalStore,
} from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { Spinner } from '@/kit/feedback/spinner';
import { FilterChip } from '@/kit/forms/filter-chip';
import { useLowData } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import { clockText, megabytes } from './media-text';

export type VideoQuality = 'lowData' | 'standard';
/** One signed address for each quality. */
export type PlayAddresses = Record<VideoQuality, string>;

/** What `onAsk` throws when the server gives no address. */
export class PlayRefused extends Error {
    constructor(
        /** The HTTP status; 0 when no answer came. */
        readonly status: number,
        readonly retryAfter: string | null = null,
    ) {
        super(`No address to play: ${status}`);
    }
}

type State =
    | { phase: 'idle' | 'asking' | 'open' | 'gone' | 'failed' }
    | { phase: 'busy'; seconds: number };

/** A phone, also one held sideways: the shorter side of the screen in CSS pixels. */
const PHONE = 640;
const QUALITIES = [
    ['lowData', 'site_videos.low_data'],
    ['standard', 'site_videos.standard'],
] as const;
/** So often the player waits by itself for a busy network before it leaves the next try to the visitor. */
const WAITS = 3;

const never = () => () => undefined;
const isPhone = () => Math.min(screen.width, screen.height) < PHONE;

/** The seconds of a Retry-After header, within reason: a wrong header must not stop the player for an hour. */
function waitOf(retryAfter: string | null): number {
    const seconds = Number.parseInt(retryAfter ?? '', 10);

    return Number.isNaN(seconds) ? 30 : Math.min(120, Math.max(1, seconds));
}

export function VideoPlayer({
    title,
    seconds,
    poster,
    bytes,
    captions,
    onAsk,
    allHref,
    className,
}: {
    title: string;
    /** How long the video is. */
    seconds: number;
    /** Null: a plain tile in the brand colour with the title. */
    poster: string | null;
    bytes: Record<VideoQuality, number>;
    /** The address of a WebVTT file, and the language of its words. */
    captions?: { src: string; language: string };
    /** Asks the server for new addresses; throws PlayRefused. Called at every first press, never at mount. */
    onAsk: () => Promise<PlayAddresses>;
    /** Where a visitor goes when the video is no longer there. */
    allHref: string;
    className?: string;
}) {
    const { t, digits } = useI18n();
    const lowData = useLowData();
    const phone = useSyncExternalStore(never, isPhone, () => true);
    const [taken, setTaken] = useState<VideoQuality | null>(null);
    // Low data switched on while the large file is taken up: the small one from now on. Switched off changes nothing:
    // more data is only ever the visitor's own choice.
    const [saving, setSaving] = useState(lowData);
    if (saving !== lowData) {
        setSaving(lowData);
        if (lowData && taken === 'standard') {
            setTaken('lowData');
        }
    }
    const [state, setState] = useState<State>({ phase: 'idle' });
    /** The file that plays or will play: until one is taken up, the one that fits the setting and the screen. */
    const quality = taken ?? (lowData || phone ? 'lowData' : 'standard');
    /** The same for what runs later than this render: a wait or an answer goes on with the file of that moment. */
    const file = useRef(quality);

    const root = useRef<HTMLDivElement>(null);
    const video = useRef<HTMLVideoElement>(null);
    const addresses = useRef<PlayAddresses | null>(null);
    /** Where the visitor is, kept here because the element forgets it with every new address. */
    const second = useRef(0);
    /** True from a new address until the element knows the film: until then its own time means nothing. */
    const moving = useRef(false);
    /** Refusals since the film last ran. */
    const refused = useRef({ expired: 0, busy: 0 });
    /** Counts the tries: an answer to an older one is dropped. */
    const turn = useRef(0);
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined);

    useEffect(() => {
        const element = video.current;

        return () => {
            turn.current += 1;
            clearTimeout(timer.current);
            if (element?.hasAttribute('src')) {
                // A page that is left behind must not go on loading.
                element.removeAttribute('src');
                element.load();
            }
        };
    }, []);

    /** Sets which file it is, for the buttons and for every later step. */
    const take = (next: VideoQuality) => {
        file.current = next;
        setTaken(next);
    };

    /** Gives the element its file. A film that stands still goes on standing. */
    const load = (play: boolean) => {
        const element = video.current;
        if (element === null || addresses.current === null) {
            return;
        }
        moving.current = true;
        element.src = addresses.current[file.current];
        if (play) {
            // A browser that will not start by itself shows its controls, and one more tap plays.
            element.play().catch(() => undefined);
        }
    };

    const open = async () => {
        const mine = ++turn.current;
        clearTimeout(timer.current);

        if (addresses.current === null) {
            setState({ phase: 'asking' });
            try {
                const answer = await onAsk();
                if (mine !== turn.current) {
                    return;
                }
                addresses.current = answer;
            } catch (error) {
                if (mine === turn.current) {
                    refuse(
                        error instanceof PlayRefused
                            ? error
                            : new PlayRefused(0),
                    );
                }

                return;
            }
        }

        load(true);
        setState({ phase: 'open' });
    };

    const refuse = ({ status, retryAfter }: PlayRefused) => {
        if (status === 404) {
            setState({ phase: 'gone' });
        } else if (status === 429 && refused.current.busy < WAITS) {
            const wait = waitOf(retryAfter);
            refused.current.busy += 1;
            setState({ phase: 'busy', seconds: wait });
            timer.current = setTimeout(() => void open(), wait * 1000);
        } else if (status === 403 && refused.current.expired < 1) {
            refused.current.expired += 1;
            addresses.current = null;
            void open();
        } else {
            setState({ phase: 'failed' });
        }
    };

    const start = (wanted: VideoQuality) => {
        take(wanted);
        refused.current = { expired: 0, busy: 0 };
        addresses.current = null;
        moving.current = true;
        // The old address goes first, or load() would fetch it once more. load() stands inside the click, before
        // anything is asked: Safari then counts the later start as the visitor's own.
        video.current?.removeAttribute('src');
        video.current?.load();
        void open();
    };

    const choose = (next: VideoQuality) => {
        if (next === quality || state.phase === 'idle') {
            take(next);
        } else if (state.phase === 'open') {
            take(next);
            void open();
        } else {
            start(next);
        }
    };

    // The setting of the page changed the file, not a button here: a film on the screen moves over at once, and a wait or
    // an answer still to come finds the new file.
    const follow = useEffectEvent((next: VideoQuality) => {
        if (file.current === next) {
            return;
        }
        file.current = next;
        if (state.phase === 'open') {
            turn.current += 1;
            load(video.current?.paused === false);
        }
    });
    useEffect(() => {
        follow(quality);
    }, [quality]);

    /** The element gave up on its address: why, only the server can say. */
    const findOut = async () => {
        const address = video.current?.getAttribute('src');
        if (!address) {
            return;
        }
        const mine = ++turn.current;
        const answer = await fetch(address, {
            headers: { Range: 'bytes=0-1' },
            cache: 'no-store',
        }).then(
            (response) =>
                new PlayRefused(
                    response.status,
                    response.headers.get('Retry-After'),
                ),
            () => new PlayRefused(0),
        );
        if (mine === turn.current) {
            refuse(answer);
        }
    };

    const keepSecond = () => {
        if (!moving.current && video.current) {
            second.current = video.current.currentTime;
        }
    };

    const phase = state.phase;
    const covered = phase !== 'open';

    // The button that was pressed is gone: the keyboard goes on with the film, or with the way out when there is no
    // film. A visitor who went on to something else on the page is left there.
    useEffect(() => {
        const held = document.activeElement;
        if (
            held !== null &&
            held !== document.body &&
            !root.current?.contains(held)
        ) {
            return;
        }
        if (phase === 'open') {
            video.current?.focus({ preventScroll: true });
        } else if (phase === 'failed' || phase === 'gone') {
            root.current
                ?.querySelector<HTMLElement>('[role=alert] :is(a, button)')
                ?.focus({ preventScroll: true });
        }
    }, [phase]);

    return (
        <div
            ref={root}
            className={cn('flex min-w-0 flex-col gap-3', className)}
        >
            <div className="relative isolate aspect-video overflow-hidden rounded-xl bg-surface-inverse-deep max-md:rounded-lg">
                {/* A film with speech brings its captions; without speech there is nothing to write. */}
                {/* oxlint-disable-next-line jsx-a11y/media-has-caption */}
                <video
                    ref={video}
                    aria-label={title}
                    controls={!covered}
                    tabIndex={covered ? -1 : 0}
                    playsInline
                    preload="none"
                    poster={poster ?? undefined}
                    controlsList="nodownload"
                    className="size-full"
                    onLoadedMetadata={({ currentTarget }) => {
                        if (second.current > 0) {
                            currentTarget.currentTime = second.current;
                        }
                        moving.current = false;
                    }}
                    onTimeUpdate={keepSecond}
                    onSeeking={keepSecond}
                    onPlaying={() => {
                        refused.current = { expired: 0, busy: 0 };
                    }}
                    onEnded={() => {
                        // Whatever file comes next begins at the start.
                        second.current = 0;
                    }}
                    onError={() => void findOut()}
                >
                    {captions ? (
                        <track
                            kind="captions"
                            src={captions.src}
                            srcLang={captions.language}
                            default
                        />
                    ) : null}
                </video>
                {poster === null && (phase === 'idle' || phase === 'asking') ? (
                    <CoverTile title={title} large />
                ) : null}
                {phase === 'idle' || phase === 'asking' ? (
                    <>
                        <button
                            type="button"
                            disabled={phase === 'asking'}
                            aria-busy={phase === 'asking' || undefined}
                            onClick={() => start(quality)}
                            className="group/play absolute inset-0 flex items-center justify-center"
                        >
                            <span className="flex size-18 items-center justify-center rounded-full bg-surface-inverse-deep text-text-on-inverse transition-transform group-hover/play:scale-105 motion-reduce:transition-none max-md:size-14">
                                {phase === 'asking' ? (
                                    <Spinner />
                                ) : (
                                    <>
                                        <Icon icon={Play} />
                                        <span className="sr-only">
                                            {t('site_videos.play')}
                                        </span>
                                    </>
                                )}
                            </span>
                        </button>
                        <LengthBadge seconds={seconds} />
                    </>
                ) : null}
                {phase === 'busy' || phase === 'gone' || phase === 'failed' ? (
                    <Notice alert={phase !== 'busy'}>
                        {state.phase === 'busy' ? (
                            <>
                                <Spinner decorative />
                                <p>
                                    {t('site_videos.busy', {
                                        n: state.seconds,
                                    })}
                                </p>
                            </>
                        ) : null}
                        {phase === 'gone' ? (
                            <>
                                <p>{t('site_videos.gone')}</p>
                                <Button asChild variant="secondary">
                                    <Link href={allHref}>
                                        {t('site_videos.all')}
                                    </Link>
                                </Button>
                            </>
                        ) : null}
                        {phase === 'failed' ? (
                            <>
                                <p>{t('site_videos.failed')}</p>
                                <Button
                                    variant="secondary"
                                    onClick={() => start(quality)}
                                >
                                    {t('common.actions.retry')}
                                </Button>
                            </>
                        ) : null}
                    </Notice>
                ) : null}
            </div>
            {phase === 'gone' ? null : (
                <div
                    role="group"
                    aria-label={t('site_videos.quality_label')}
                    className="flex flex-wrap gap-2"
                >
                    {QUALITIES.map(([name, word]) => (
                        <FilterChip
                            key={name}
                            selected={quality === name}
                            onSelectedChange={() => choose(name)}
                            className="min-h-touch"
                        >
                            {t(word, { mb: megabytes(bytes[name], digits) })}
                        </FilterChip>
                    ))}
                </div>
            )}
        </div>
    );
}

/** The words over the picture when the film cannot go on. */
function Notice({ alert, children }: { alert: boolean; children: ReactNode }) {
    return (
        <div
            role={alert ? 'alert' : 'status'}
            className="absolute inset-0 flex flex-col items-center justify-center gap-4 bg-surface-inverse-deep p-4 text-center text-body text-text-on-inverse max-md:gap-2"
        >
            {children}
        </div>
    );
}

/** The length in the corner of a cover. */
export function LengthBadge({ seconds }: { seconds: number }) {
    const { t, digits } = useI18n();
    const time = clockText(seconds, digits);

    return (
        <span className="pointer-events-none absolute right-2 bottom-2 rounded-sm bg-surface-inverse-deep px-1.5 py-0.5 text-caption text-text-on-inverse">
            <span aria-hidden>{time}</span>
            <span className="sr-only">{t('site_videos.length', { time })}</span>
        </span>
    );
}

/** A video without a cover: its title on the brand colour. The same words stand beside it, so it is not read out. */
export function CoverTile({
    title,
    large = false,
}: {
    title: string;
    large?: boolean;
}) {
    return (
        <span
            aria-hidden
            className={cn(
                'absolute inset-0 flex bg-surface-primary p-4 text-text-on-primary',
                large
                    ? 'items-start text-h1 max-md:text-h2'
                    : 'items-center justify-center text-center text-body-strong',
            )}
        >
            <span className="line-clamp-2 break-words">{title}</span>
        </span>
    );
}
