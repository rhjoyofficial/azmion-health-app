// The props contract of the video pages of the admin panel (plan-WP-23, 23a): library, one video, approval and topics. The rules
// at the top of console-videos.d.ts hold here too. What is added for staff:
// - The names of staff stand here (who took it off, who judged): these pages are for staff only.
//   Except on an own video: whoever holds a staff login and a doctor login reads null instead of the name (DoctorIdentityCheck).
// - A doctor is named as the public page names them: title, name, BMDC number. No phone, no login, no id.
// - What a content editor may not do with a doctor's video arrives as null, and the server refuses it anyway (404).
// - A doctor's video in `draft`, `processing`, `failed` or `ready` is the doctor's own work (decision 32): staff see that it is
//   there, whose it is, its state, its length, when it was made and how long it hangs. Title, text, topic, language, cover and
//   preview are null, for every member of staff. HealthVideoPolicy says so (`readContent`), and the page only repeats it.
// - A doctor's video that is not published has `coverUrl` and `preview` only for a reader who decides
//   (`education.doctor_videos.decide`; HealthVideoPolicy `seeCover`, `watch`).
// - Beside every field in which staff write a reason or a note stands `videos_common.doctor_reads`: "The doctor reads this. Name
//   nobody." The page never adds who complained.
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
    /** Null: the doctor has not sent it. The page writes the state in its place, "Not sent by the doctor yet". So are `topic` and `language`. */
    title: string | null;
    href: string;
    state: VideoState;
    publisher: VideoPublisher;
    topic: Bilingual | null;
    language: VideoLanguage | null;
    seconds: number | null;
    /** Null too: not sent, not published and the reader does not decide, or the film is gone. */
    coverUrl: string | null;
    createdAt: IsoTime;
    publishedAt: IsoTime | null;
    views: number | null;
    isPublic: boolean;
    /** Null: nothing hangs. */
    stuck: StuckFilm | null;
    /** The film failed on our side: staff have to start the work again (`tryAgain` on its page). */
    waitsForStaff: boolean;
};

export type VideoLibraryPageProps = {
    /** Newest first; cursor mode, 20 rows. */
    videos: Paginated<LibraryRow>;
    /**
     * Validated; null: not asked. The address takes `filter[state]`, `filter[publisher]`, `filter[topic]` and `cursor`. With a
     * topic asked, a doctor's video that was not sent is not found: the answer would tell its topic.
     */
    filters: {
        state: VideoState | null;
        publisher: 'doctor' | 'company' | null;
        topic: string | null;
    };
    /** To look for videos: also those that were switched off. A new video chooses from `create.topics`. */
    topics: (VideoTopicChoice & { isActive: boolean })[];
    /** Null: the reader may not upload company videos, or has too many that are not finished (then `unfinished` says so). */
    create: NewVideoForm | null;
    /** The company videos of the reader without a finished film, and how many there may be. Null: the reader may not upload any. */
    unfinished: { now: number; max: number } | null;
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
    /** Null: the doctor has not sent it (decision 32). */
    text: VideoText | null;
    /** To choose from while `actions.save` is there; else only the one it has, and none when `text` is null. */
    topics: VideoTopicChoice[];
    /** Of a video that was not sent: `placeInQueue` and `uploaded` are null. */
    film: FilmStatus;
    /** Why it failed, as staff read it (memory: "it may have been the server"); null: not failed. */
    failedBecauseForStaff: string | null;
    stuck: StuckFilm | null;
    limits: FilmLimits;
    preview: VideoPreview | null;
    isPublic: boolean;
    /** What is missing before the public website may show it. The switch refuses while something stands here. */
    websiteLacks: ('doctors_yes' | 'captions')[];
    submittedAt: IsoTime | null;
    publishedAt: IsoTime | null;
    views: number | null;
    /**
     * `by` null: it is the reader's own video. `reason` null: a doctor's video, and the reader does not decide about them (as
     * `rounds`): it can tell what is in the film.
     */
    takenOff: {
        by: string | null;
        reason: string | null;
        at: IsoTime;
    } | null;
    /**
     * Staff said that a person is shown who may not be shown. `reason` null: it was said with "sent back" or "taken off", or the
     * reader does not decide about this doctor's video.
     */
    personShown: {
        reason: string | null;
        at: IsoTime;
        /** Other videos with the same film that people can watch now. Nothing takes them off by itself: staff open each one. */
        stillLive: OtherVideo[];
    } | null;
    /**
     * A company video only: what staff did before with the very same film in other videos, the hardest first. A film that was only sent
     * back or taken off is published all the same; one that shows a person never is (plan-WP-23 decision 18).
     */
    sameFilm: ({
        what: 'person_shown' | 'taken_off' | 'sent_back';
    } & OtherVideo)[];
    /** Staff took this very film off this video before, and `takenOff` does not say so. Null: they did not, or it was not sent. */
    sameFilmTakenOffAt: IsoTime | null;
    /** Every round of the approval, newest first. Null: the reader does not decide about doctors' videos, or a company video. */
    rounds: ReviewRound[] | null;
    actions: LibraryVideoActions;
};

/** `title` null: its doctor works on it, and staff do not read it. */
export type OtherVideo = { title: string | null; href: string };

/** One answer of a reviewer. */
export type ReviewRound = {
    decision: 'approved' | 'sent_back';
    /** Null: it is the reader's own video. */
    by: string | null;
    at: IsoTime;
    /** The film that is in the video now; false: the answer was about another one. */
    isSameFilm: boolean;
    note: string | null;
};

/** Null: not in this state, or not for this reader. */
export type LibraryVideoActions = {
    back: string;
    /**
     * GET the record history page (type `video`). Of a doctor's video only for a reader who decides, when it was sent, and never on
     * an own one (HealthVideoPolicy `readHistory`): it names who judged, and why.
     */
    history: string | null;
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
    /** DELETE { version }: back to the picture out of the film. Null: it is the cover already, or none is known. */
    filmCover: string | null;
    /** DELETE { version }: takes the subtitles away; a film in which somebody speaks leaves the public website with them. */
    removeCaptions: string | null;
    /** PUT { is_public }: the public website (AD-68). Only while it is published, and for who may change the website. */
    website: string | null;
    /** POST: cut the stored original again. */
    tryAgain: string | null;
    /** POST: stop the work; the film is `failed` for good. The page asks first. */
    giveUp: string | null;
    /**
     * POST { reason, person_shown }: reason 5 to 500 characters, person_shown true or false. True (`videos_common.person_shown`):
     * from this moment nobody can play the film any more, it is removed for good and the video never comes back (decision 31).
     * The page asks once more before it sends the tick.
     */
    unpublish: string | null;
    /**
     * POST { reason, version }: "a person is shown who may not be shown", said about a video that is `rejected` or `unpublished`
     * already, or `ready` with a film that was sent before (the doctor has it back): `text` and `preview` are null then, and the
     * video goes to `rejected`. Reason 5 to 500 characters; the doctor reads it. The film is gone for everybody at once; the page
     * asks once more before it sends. Null when it was said before.
     */
    markPersonShown: string | null;
    /** POST: a company video that was taken off. */
    publishAgain: string | null;
    /** DELETE { version }: a company video that was never published, while no work on its film is under way (decision 35). */
    remove: string | null;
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
    takenOffBefore: { by: string | null; reason: string; at: IsoTime } | null;
    /** Staff took this very film off this video before another one was approved for it. Null: no, or `takenOffBefore` says it. */
    sameFilmTakenOffAt: IsoTime | null;
    /** The same film was taken off or sent back before in ANOTHER video, perhaps under another title. */
    isKnownFilm: boolean;
    /** The same film shows a person who may not be shown. It can only be sent back: "approve" answers 409 `film_closed`. */
    isClosedFilm: boolean;
    /** Other videos with the same film that people can watch now: with the mark they need a decision too. */
    stillLive: OtherVideo[];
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
     * POST { decision: 'approved' | 'sent_back', checks, note, person_shown, version } with an Idempotency-Key. `sent_back` needs
     * the note. `person_shown` goes with `sent_back` only and means the same as at `unpublish`: the film is removed for good.
     * Null: it is the reader's own video, and the page says that somebody else has to decide. The answer opens this page again, or
     * `page` when the film was marked and can still be watched in another video.
     */
    answer: string | null;
    /** The page of this video in the library. */
    page: string;
};

// ---------------------------------------------------------------- component `admin/videos/topics`

export type VideoTopicRow = {
    /** The word in the public address; it never changes. */
    key: string;
    name: Bilingual;
    sort: number;
    isActive: boolean;
    /** Videos under it whose topic staff may read: a doctor's video that was not sent is not counted (decision 32). */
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

export type VideoReportReason =
    | 'person_shown'
    | 'unsafe_advice'
    | 'wrong_information'
    | 'advertising'
    | 'copyright'
    | 'offensive'
    | 'not_health'
    | 'other';

/** One video with open reports (plan-WP-23 decision 23). Nothing here says who reported: no page does, for nobody. */
export type ReportedVideo = {
    /** Null: its doctor has it back and works on it (decision 32). */
    title: string | null;
    href: string;
    state: VideoState;
    publisher: VideoPublisher;
    /** The reader is the doctor of this video: no number, no reason, no note and no answer. */
    isOwn: boolean;
    /** Different people. Null: an own video. */
    people: number | null;
    /** The hardest first. */
    reasons: { reason: VideoReportReason; count: number }[];
    /** Somebody is shown who may not be, or the advice is unsafe: these stand on top. */
    isUrgent: boolean;
    firstAt: IsoTime | null;
    /** Newest first. Null: the reader may not answer, so reads numbers only. */
    notes: { reason: VideoReportReason; note: string; at: IsoTime }[] | null;
    moreNotes: number;
    /** POST { answer: 'dismissed' | 'actioned', reason, person_shown, version } with an Idempotency-Key: one answer for all of them. */
    answer: string | null;
    /** Another report makes this one old. */
    version: string | null;
    /** It is published: "actioned" takes it off. */
    canComeOff: boolean;
    /** person_shown may be sent with "actioned". */
    canMarkPerson: boolean;
};

/** component `admin/videos/reports` */
export type VideoReportsPageProps = {
    /** Numbered pages, 20 rows. */
    videos: Paginated<ReportedVideo>;
    maxNoteLength: number;
};

/** The four Inertia components of the staff and their props. */
export type AdminVideoPageComponents = {
    'admin/videos/index': VideoLibraryPageProps;
    'admin/videos/show': LibraryVideoPageProps;
    'admin/videos/review': VideoReviewPageProps;
    'admin/videos/topics': VideoTopicsPageProps;
    'admin/videos/reports': VideoReportsPageProps;
};
