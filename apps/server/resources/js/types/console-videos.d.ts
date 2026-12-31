// The props contract of the doctor's video pages (plan-WP-23, 23a): `console/videos/index` and `console/videos/edit`, and the
// answers of the upload, which the pages of the staff share. The controllers send exactly these keys (a Pest test compares them
// through VideoPagesContract), the pages are built against them.
//
// Rules that hold for every type here:
// - Every address a page opens or posts to arrives as a prop, or it is null and the button is not shown. A page never builds one;
//   the only gap to fill is `{number}` in `FilmUploadUrls.piece`.
// - The original film has no address anywhere. The two versions are asked for by a press (`play`) and stand in no first HTML.
// - A doctor never reads the name of the member of staff who decided, only that somebody did, why and when.
// - No file name, no id of a stored file, no id of an upload or a run, and no number of reports.
// - `coverUrl` and `captionsUrl` are always the signed-in address of this surface (`/console/media/...`, `/admin/media/...`): it
//   asks the policy every time and is kept by nobody (`no-store`). Never the public address, also not for a public video.
// - A moment is ISO 8601 (UTC), a length is whole seconds, a size is bytes.
// - `version` goes back with a save as it came. An old one is answered 409 `stale_write`: the page is visited again.
// - Words that depend on a code of the server come ready to read in the language of the page (`failedBecause`, `promises[].text`).
//   The words of a state are the page's own: `videos_common.state.<state>` for the doctor, `admin_videos.state.<state>` for staff.
import type { Paginated } from '@/kit/data/list-query';
import type { Bilingual, IsoTime } from '@/types/doctors-pages';

export type VideoState =
    | 'draft'
    | 'processing'
    | 'failed'
    | 'ready'
    | 'in_review'
    | 'rejected'
    | 'published'
    | 'unpublished';

export type VideoLanguage = 'bn' | 'en';

/** An active topic, or the one the video already has. */
export type VideoTopicChoice = { id: string; name: Bilingual };

/** What the server takes; the page says it before a film is chosen, and the server asks again. */
export type FilmLimits = {
    maxMb: number;
    maxMinutes: number;
    /** `videos.upload_hours`: how long an upload that stopped may go on. */
    uploadHours: number;
};

// ---------------------------------------------------------------- The upload (shared with the staff)

/** The four addresses of one film on its way (plan-WP-23 decision 1). */
export type FilmUploadUrls = {
    /** POST { size_bytes, extension: 'mp4' | 'mov' } -> 201 FilmUploadState. The same size again while one is open: 200, the open one.
     *  409 `upload_running` with `running: { title, href }`: a film of another video of this person is on its way. */
    open: string;
    /**
     * GET -> FilmUploadState; 404: no upload is open. DELETE { arrived_bytes } (what the page believes has arrived) -> 204, the film is
     * thrown away; 409 `more_has_arrived` with `arrivedBytes`: nothing happened; `video_state_changed`: it is whole.
     */
    state: string;
    /** PUT raw bytes with `Content-SHA256` (64 hex) and `Film-Size` -> 204. Holds `{number}`, counted from 1. */
    piece: string;
    /** POST -> 204; 409 `pieces_missing` with `missing: number[]`. */
    complete: string;
};

/** The JSON answer of `open` and `state`. */
export type FilmUploadState = {
    sizeBytes: number;
    /** Every piece is this long, the last one is the rest. */
    pieceBytes: number;
    pieces: number;
    expiresAt: IsoTime;
    /** What the server has. The page reads the same part of the chosen file and compares: another code = another film. */
    arrived: { number: number; sizeBytes: number; sha256: string }[];
};

/** Where the film of the video stands. */
export type FilmStatus = {
    /**
     * `none`: no film yet. `uploading`: some pieces are there. `waiting` and `preparing`: the server has it. `failed`. `there`: both
     * versions are ready. `gone`: nobody can play it any more, neither the doctor nor the staff, and nothing brings it back
     * (plan-WP-23 decisions 26 and 31). Then `preview` and every `coverUrl` are null, and of the actions only the links
     * stay. It is `gone` as soon as staff marked it, also while the files are still being removed.
     */
    state:
        | 'none'
        | 'uploading'
        | 'waiting'
        | 'preparing'
        | 'failed'
        | 'there'
        | 'gone';
    /** Only `there`. */
    seconds: number | null;
    /** Only `waiting`: 1 = the next one. */
    placeInQueue: number | null;
    /** `waiting` or `preparing` for more than 60 minutes: "this takes longer than usual". */
    isSlow: boolean;
    /** Only `failed`: the reason in plain words, with what to do. */
    failedBecause: string | null;
    /** `failed` on our side: the film is good, and staff have to start the work again. */
    waitsForStaff: boolean;
    /** Only `gone`: why, in plain words (`videos_common.gone.*`). A legal hold is never named. */
    goneBecause: string | null;
    /** Only `uploading`: how much is there, so that the page can offer to go on. */
    uploaded: {
        bytes: number;
        ofBytes: number;
        until: IsoTime;
        /** False: a colleague is sending it. Only that person can throw it away; whoever ticks the promises takes it over. */
        isOwn: boolean;
    } | null;
};

/** The preview of a film that is `there`. */
export type VideoPreview = {
    /** POST -> VideoPlay. */
    play: string;
    coverUrl: string | null;
    /** A WebVTT file of this server; null: no subtitles. */
    captionsUrl: string | null;
    /** The size of each version, for the two quality buttons. */
    bytes: { standard: number; lowData: number };
};

/** The JSON answer of `play`: two signed addresses. A refused piece means: ask again. */
export type VideoPlay = { standard: string; lowData: string };

// ---------------------------------------------------------------- component `console/videos/index`

export type MyVideoRow = {
    title: string;
    /** The page of the video. */
    href: string;
    state: VideoState;
    topic: Bilingual;
    language: VideoLanguage;
    seconds: number | null;
    coverUrl: string | null;
    /** The last change. */
    changedAt: IsoTime;
    publishedAt: IsoTime | null;
    /** Views by signed-in patients; null while it was never published. */
    views: number | null;
};

export type MyVideosPageProps = {
    /** The one changed last first; cursor mode, 20 rows. */
    videos: Paginated<MyVideoRow>;
    /** Validated; null: every state. The address takes `filter[state]` and `cursor` (App\Core\Http\ListQuery). */
    filters: { state: VideoState | null };
    /** True while the work of the doctor is paused: read and take off only, and the page says why there is no "New video". */
    isSuspended: boolean;
    /** Null: suspended, or too many videos are not sent yet (then `unfinished.now` is `unfinished.max`). */
    create: NewVideoForm | null;
    unfinished: { now: number; max: number };
};

export type NewVideoForm = {
    /** POST { title, description, topic_id, language, has_speech } with an Idempotency-Key -> the page of the new video. */
    url: string;
    topics: VideoTopicChoice[];
    limits: FilmLimits;
};

// ---------------------------------------------------------------- component `console/videos/edit`

/** The text of a video as the form sends it back. */
export type VideoText = {
    /** 3 to 120 characters. */
    title: string;
    /** Up to 2,000 characters, plain text. */
    description: string | null;
    topicId: string;
    language: VideoLanguage;
    /** Somebody speaks: then the public website needs subtitles (decision 24). */
    hasSpeech: boolean;
};

export type MyVideoPageProps = {
    state: VideoState;
    version: string;
    text: VideoText;
    topics: VideoTopicChoice[];
    film: FilmStatus;
    limits: FilmLimits;
    /** Null: there is no film to watch. */
    preview: VideoPreview | null;
    /** The doctor's yes for the public website. Changed in every state; a no takes the video off the website at once. */
    website: {
        isAllowed: boolean;
        isPublicNow: boolean;
        /** "For the public website this film needs subtitles." */
        needsCaptions: boolean;
    };
    /**
     * What the reviewer wrote. It stays while the doctor puts it right, until the video is sent again. Null in `rejected` when no
     * reviewer sent it back: then `personShown` says why.
     */
    sentBack: { note: string; at: IsoTime } | null;
    /**
     * `by`: `me`, `staff`, or `system` when the doctor had left. In `unpublished`; what staff wrote stays until the video is sent
     * again, as `sentBack` does.
     */
    takenOff: {
        by: 'me' | 'staff' | 'system';
        reason: string;
        at: IsoTime;
    } | null;
    /**
     * Staff said that a person is shown who may not be shown. `reason` null: read the note of `sentBack` or `takenOff`. Never who
     * said it, and never who complained.
     */
    /** Why the office judged against the video after its doctor had taken it off alone. */
    officeSaid: { reason: string; at: IsoTime } | null;
    personShown: { reason: string | null; at: IsoTime } | null;
    submittedAt: IsoTime | null;
    publishedAt: IsoTime | null;
    /** As in the row. */
    views: number | null;
    /** Published, but not shown now because the doctor may not be booked at the moment (decision 19). */
    isHiddenWithDoctor: boolean;
    /** Null: it cannot be sent in this state. */
    submit: SubmitForm | null;
    actions: MyVideoActions;
};

/** The three promises and "send" (decisions 16 and 18). */
export type SubmitForm = {
    /** POST { promises: { rights, people, general }, wording_version, version } with an Idempotency-Key. */
    url: string;
    wordingVersion: string;
    promises: { key: 'rights' | 'people' | 'general'; text: string }[];
    /**
     * Whether approval is switched on, the same for every video of every doctor. True: "a person looks at it first". False: "it may
     * be checked first" (`videos_common.may_be_checked`). Never why, and never whether THIS film is known: that would tell a
     * doctor that a film was refused, perhaps one of somebody else. It is asked only when the video is sent (decision 34).
     */
    needsApproval: boolean;
};

/** Null: not in this state, or not while suspended. */
export type MyVideoActions = {
    /** PATCH VideoText with snake_case keys, and version. Opens a video that was sent back or taken off again (`ready`). */
    save: string | null;
    upload: FilmUploadUrls | null;
    /** POST { version }: throws the film away, with cover and subtitles, and starts again. The page asks first. */
    anotherFilm: string | null;
    /** POST multipart { cover, version }. */
    cover: string | null;
    /** POST multipart { captions, version }: a WebVTT file up to 512 KB. */
    captions: string | null;
    /** DELETE { version }: back to the picture out of the film. Null: it is the cover already, or none is known. */
    filmCover: string | null;
    /** DELETE { version }: takes the subtitles away; a film in which somebody speaks leaves the public website with them. */
    removeCaptions: string | null;
    /** PUT { allowed }, answered with 204 and no page. Null: the film is gone, so no website will ever show it. */
    website: string | null;
    /** POST: back from the approval. */
    takeBack: string | null;
    /** POST { reason } 5 to 500 characters. */
    withdraw: string | null;
    /** DELETE { version }: only a video that was never sent. */
    remove: string | null;
    back: string;
};

/** The two Inertia components of the doctor's videos and their props. */
export type ConsoleVideoPageComponents = {
    'console/videos/index': MyVideosPageProps;
    'console/videos/edit': MyVideoPageProps;
};
