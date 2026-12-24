// The props contract of the video pages of the admin panel (plan-WP-23, 23a): library, one video, approval and topics. The rules
// at the top of console-videos.d.ts hold here too. What is added for staff:
// - The names of staff stand here (who took it off, who judged): these pages are for staff only.
// - A doctor is named as the public page names them: title, name, BMDC number. No phone, no login, no id.
// - What a content editor may not do with a doctor's video arrives as null, and the server refuses it anyway (404).
// - Nothing here says that a video was reported: that is 23b, on a page of its own.
import type { Paginated } from '@/kit/data/list-query';
import type {
    FilmLimits,
    FilmStatus,
    FilmUploadUrls,
    NewVideoForm,
    VideoLanguage,
    VideoPreview,
    VideoState,
    VideoText,
    VideoTopicChoice,
} from '@/types/console-videos';
import type { Bilingual, IsoTime } from '@/types/doctors-pages';

export type VideoPublisher =
    | { kind: 'company' }
    | {
          kind: 'doctor';
          title: string | null;
          name: string;
          bmdcNumber: string;
          /** False: the doctor may not be booked now, so patients do not see the video, whatever its state. */
          isListed: boolean;
      };

/** Work on a film that did not end by itself (decision 7). */
export type StuckFilm = {
    /** Minutes since the work on it began. */
    minutes: number;
    /** 1 to 3. */
    attempt: number;
};

// ---------------------------------------------------------------- component `admin/videos/index`

export type LibraryRow = {
    title: string;
    href: string;
    state: VideoState;
    publisher: VideoPublisher;
    topic: Bilingual;
    language: VideoLanguage;
    seconds: number | null;
    coverUrl: string | null;
    createdAt: IsoTime;
    publishedAt: IsoTime | null;
    views: number | null;
    isPublic: boolean;
    /** Null: nothing hangs. */
    stuck: StuckFilm | null;
};

export type VideoLibraryPageProps = {
    /** Newest first; cursor mode, 20 rows. */
    videos: Paginated<LibraryRow>;
    /** Validated; null: not asked. The address takes `filter[state]`, `filter[publisher]`, `filter[topic]` and `cursor`. */
    filters: {
        state: VideoState | null;
        publisher: 'doctor' | 'company' | null;
        topic: string | null;
    };
    topics: VideoTopicChoice[];
    /** Null: the reader may not upload company videos. */
    create: NewVideoForm | null;
    /** Null: the reader may not decide. `waiting`: how many; `oldestAt`: since when the oldest one waits. */
    review: { href: string; waiting: number; oldestAt: IsoTime | null } | null;
    /** Null: the reader may not change topics. */
    topicsHref: string | null;
};

// ---------------------------------------------------------------- component `admin/videos/show`

export type LibraryVideoPageProps = {
    state: VideoState;
    version: string;
    publisher: VideoPublisher;
    text: VideoText;
    topics: VideoTopicChoice[];
    film: FilmStatus;
    /** Why it failed, as staff read it (memory: "it may have been the server"); null: not failed. */
    failedBecauseForStaff: string | null;
    stuck: StuckFilm | null;
    limits: FilmLimits;
    preview: VideoPreview | null;
    isPublic: boolean;
    submittedAt: IsoTime | null;
    publishedAt: IsoTime | null;
    views: number | null;
    takenOff: { by: string; reason: string; at: IsoTime } | null;
    /** Every round of the approval, newest first. Empty for a company video. */
    rounds: ReviewRound[];
    actions: LibraryVideoActions;
};

/** One answer of a reviewer. */
export type ReviewRound = {
    decision: 'approved' | 'sent_back';
    by: string;
    at: IsoTime;
    note: string | null;
};

/** Null: not in this state, or not for this reader. */
export type LibraryVideoActions = {
    back: string;
    history: string;
    /** To the approval page with this video open. */
    review: string | null;
    /** PATCH VideoText with snake_case keys, and version (company videos). */
    save: string | null;
    /** The first `open` also takes { promises, wording_version }: a company film is published as soon as it is ready. */
    upload: FilmUploadUrls | null;
    promises: {
        wordingVersion: string;
        items: { key: 'rights' | 'people' | 'general'; text: string }[];
    } | null;
    /** POST { version }. */
    anotherFilm: string | null;
    /** POST multipart { cover, version }. */
    cover: string | null;
    /** POST multipart { captions, version }. */
    captions: string | null;
    /** POST: cut the stored original again. */
    tryAgain: string | null;
    /** POST: stop the work; the film is `failed` for good. The page asks first. */
    giveUp: string | null;
    /** POST { reason } 5 to 500 characters. */
    unpublish: string | null;
    /** POST: a company video that was taken off. */
    publishAgain: string | null;
};

// ---------------------------------------------------------------- component `admin/videos/review`

export type ReviewQueueRow = {
    title: string;
    /** This page with the video open (`?video=`). */
    href: string;
    doctor: { title: string | null; name: string };
    topic: Bilingual;
    language: VideoLanguage;
    seconds: number;
    submittedAt: IsoTime;
    /** It was sent back or taken off before. */
    isAgain: boolean;
};

export type VideoReviewPageProps = {
    /** The one that waits longest first; cursor mode, 20 rows. */
    queue: Paginated<ReviewQueueRow>;
    /** The open one; null: none is open, or it does not wait any more. */
    open: VideoToReview | null;
};

/** One video with everything the decision needs, in the order the page shows it. */
export type VideoToReview = {
    /** The version this page was built from. It goes back with the answer: changed meanwhile = 409 `stale_write`. */
    version: string;
    title: string;
    description: string | null;
    topic: Bilingual;
    language: VideoLanguage;
    seconds: number;
    doctor: {
        title: string | null;
        name: string;
        bmdcNumber: string;
        photoSmallUrl: string | null;
        /** YYYY-MM-DD; null: not known. */
        registeredUntil: string | null;
        /** False: "it shows as soon as the doctor may be booked" (decision 15). */
        isListed: boolean;
    };
    preview: VideoPreview;
    submittedAt: IsoTime;
    /** When the doctor made the three promises for this film. */
    promisedAt: IsoTime;
    website: {
        isAllowed: boolean;
        /** "Without subtitles this cannot be public": shown beside the button, BEFORE the approval. */
        lacksCaptions: boolean;
    };
    /** Shown in red. Null: staff never took it off. */
    takenOffBefore: { by: string; reason: string; at: IsoTime } | null;
    /** The same film was taken off or sent back before, perhaps under another title. */
    isKnownFilm: boolean;
    rounds: ReviewRound[];
    /** The six ticks, in this order. "Approve" needs every one. */
    checks: {
        key:
            | 'watched'
            | 'advice'
            | 'cure'
            | 'advertising'
            | 'people'
            | 'language_topic';
        text: string;
    }[];
    /**
     * POST { decision: 'approved' | 'sent_back', checks, note, version } with an Idempotency-Key. `sent_back` needs the note.
     * Null: it is the reader's own video, and the page says that somebody else has to decide.
     */
    answer: string | null;
};

// ---------------------------------------------------------------- component `admin/videos/topics`

export type VideoTopicRow = {
    /** The word in the public address; it never changes. */
    key: string;
    name: Bilingual;
    sort: number;
    isActive: boolean;
    /** Videos under it in any state. */
    videos: number;
    version: string;
    /** PATCH { name_bn, name_en, sort, is_active, version }. A topic is never deleted: it is switched off. */
    save: string;
};

export type VideoTopicsPageProps = {
    /** All of them, by `sort`; there are few, so there are no pages. */
    topics: VideoTopicRow[];
    actions: {
        /** POST { key, name_bn, name_en, sort }. */
        create: string;
        back: string;
    };
};

/** The four Inertia components of the staff and their props. */
export type AdminVideoPageComponents = {
    'admin/videos/index': VideoLibraryPageProps;
    'admin/videos/show': LibraryVideoPageProps;
    'admin/videos/review': VideoReviewPageProps;
    'admin/videos/topics': VideoTopicsPageProps;
};
