// The props contract of the two public video pages (plan-WP-10 decisions 24, 24a and 39), beside site-pages.d.ts and under
// the same rules: anybody can read these props, so a key here is published, also when no screen shows it.
//
// What is never here: a status, the public flag, who uploaded or reviewed a video, a note, a count of views, the key or the
// id of a stored file, and any sign that a private video exists, or one of a doctor who may not be booked now. The id of a video stands inside its address
// and nowhere else: it is that address. The two addresses to play are asked for by a press and stand in no first HTML.
import type { SiteFrame, SitePicture, SiteSeo } from '@/types/site-pages';

/** Who made it. A company video has the brand's name and no number. */
export type SiteVideoPublisher = { name: string; bmdcNumber: string | null };

/** One video in the list or under "More videos". The whole card is one link. */
export type SiteVideoCard = {
    title: string;
    /** `/bn/videos/{video}`. */
    href: string;
    /** The length. */
    seconds: number;
    /** The Dhaka day it was published, YYYY-MM-DD. */
    publishedOn: string;
    publisher: SiteVideoPublisher;
    /** The name of its topic; null: it has none, or the topic is switched off. */
    topic: string | null;
    /** The cover; null: a plain tile with the title. */
    picture: SitePicture | null;
};

/** component `website/videos` */
export type SiteVideosPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    /** Newest first. Empty with `empty` false: nothing matches the search. */
    videos: SiteVideoCard[];
    /** Only active topics with a public video in this language. `key` is the public word of the address. */
    topics: { key: string; name: string }[];
    /** The filters in force, validated; null: not asked. The only text of the visitor in any prop. */
    filters: { q: string | null; topic: string | null };
    /** The bare list: where the search is sent (GET) and what "All videos" opens. Query names: q, topic, cursor. */
    listHref: string;
    /** The place where the next page begins: the public id of the last video shown; null on the last page. */
    olderCursor: string | null;
    /** True on every page but the first: "Newest videos" is shown. */
    laterPage: boolean;
    /** The list of the other language, only while it has a public video. */
    otherLanguageHref: string | null;
    blogHref: string;
    /** The list of a signed-in patient once its route exists (WP-23); null: no such line. */
    signedInHref: string | null;
    /** The setting `videos.disclaimer_text` in the page's language. */
    healthNote: string;
    /** No public video in this language at all: one honest line, no search, no grid. */
    empty: boolean;
};

/** The answer to a press: two signed addresses. How long they live stands on no page (privacy read L1). */
export type SiteVideoPlay = {
    standard: string;
    lowData: string;
};

/** component `website/video` */
export type SiteVideoPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    title: string;
    publisher: SiteVideoPublisher;
    topic: { name: string; href: string } | null;
    publishedOn: string;
    seconds: number;
    healthNote: string;
    /** Plain text with line breaks. Null: no such part. */
    description: string | null;
    picture: SitePicture | null;
    /** The size of each file, for the two quality buttons. */
    bytes: { standard: number; lowData: number };
    /** The subtitles (WebVTT, in the language of the page); null: nobody speaks. */
    captionsUrl: string | null;
    /** The same topic first, then the newest; never this video. Empty: no such part. */
    more: SiteVideoCard[];
    listHref: string;
    /** Only in the answer to a press (`only: ['play']`). A page must not use one that was there before. */
    play?: SiteVideoPlay;
};
