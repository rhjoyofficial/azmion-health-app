// The props contract of the health videos of a signed-in patient (plan-WP-23 decisions 19 to 24), web pages below /app/videos. The server
// sends exactly these keys and VideoPagesContract compares them.
//
// What is never here: how often a video was watched (CR-31), who else watched or reported it, a status, who uploaded or checked it, a
// note, the id or the key of a stored file, and any sign that a video exists which is not shown now.
import type { SiteVideoCard, SiteVideoPublisher } from '@/types/site-videos';
import type { SitePicture } from '@/types/site-pages';
import type { VideoReportReason } from '@/types/admin-videos';

export type VideoLanguage = 'bn' | 'en';

/** component `patient/videos/index` */
export type PatientVideosPageProps = {
    /** Newest first. Empty with `empty` false: nothing matches the search. `href` is `/app/videos/{video}`. */
    videos: SiteVideoCard[];
    /** Only active topics with a video in this language. */
    topics: { key: string; name: string }[];
    /** In force, checked. The list always stands in one language: that of the page until another one is chosen. */
    filters: {
        q: string | null;
        topic: string | null;
        language: VideoLanguage;
    };
    /** The bare list. Query names: q, topic, language, cursor. */
    listHref: string;
    /** The place where the next page begins; null on the last page. */
    olderCursor: string | null;
    /** True on every page but the first. */
    laterPage: boolean;
    /** The setting `videos.disclaimer_text` in the language of the page. */
    healthNote: string;
    /** No video in this language at all. */
    empty: boolean;
};

/** The answer to `play`: two signed addresses that live for minutes. */
export type PatientVideoPlay = { standard: string; lowData: string };

/** component `patient/videos/show` */
export type PatientVideoPageProps = {
    title: string;
    publisher: SiteVideoPublisher;
    topic: { name: string; href: string } | null;
    /** The Dhaka day, YYYY-MM-DD. */
    publishedOn: string;
    seconds: number;
    /** What is spoken and written in it. */
    language: VideoLanguage;
    healthNote: string;
    /** Plain text with line breaks. */
    description: string | null;
    picture: SitePicture | null;
    /** The size of each version. */
    bytes: { standard: number; lowData: number };
    captionsUrl: string | null;
    /** The same topic first, then the newest; never this video. */
    more: SiteVideoCard[];
    listHref: string;
    /** "Book this doctor"; null for a video of the company. */
    bookHref: string | null;
    /** Null: this person may not report. A reason stands in words `videos.reason.*`, the hardest first. */
    report: {
        /** POST { reason, note } with an Idempotency-Key; 204, or 409 `already_reported`. */
        url: string;
        reasons: VideoReportReason[];
        maxNoteLength: number;
    } | null;
    /** POST { quality: 'standard' | 'low_data' }, answers PatientVideoPlay. */
    play: string;
    /** POST { quality } when the film was watched to its end; answers 204. */
    complete: string;
};

/** The two Inertia components of the patient and their props. */
export type PatientVideoPageComponents = {
    'patient/videos/index': PatientVideosPageProps;
    'patient/videos/show': PatientVideoPageProps;
};
