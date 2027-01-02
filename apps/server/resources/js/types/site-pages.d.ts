// The props contract of every public website page of WP-10 (plan-WP-10 decision 39), without the two video
// pages: they have their own file, site-videos.d.ts, with its own review.
// Groups E1 and E2 build the pages against it with fixture props; the controllers of groups A, B and C send
// exactly these keys; SitePagesContractTest renders every page and compares the key sets (tests/Support,
// PagesContract is the reader: keep to the forms it can parse).
//
// WHO READS THESE PROPS: anybody. They stand in the first HTML of a page that needs no sign-in, so a key here
// is published, also when no screen shows it. Rules every type below follows:
// - Nothing about the visitor: no name, no account, no saved choice of a signed-in person, no address, no count
//   of visits. The one thing a visitor typed that comes back is the validated filter of the doctor list.
//   (Inertia adds the asked address itself as `url`, beside the props; no code of ours copies from it.)
// - No id of ours, with three exceptions that ARE public addresses: the doctor's public id (decision 29), the
//   file id of a picture inside a /media/ or /doctor-media/ address, the file id of the logo (WP-09). No entry
//   id, version id, topic id or user id.
// - No staff name and no time that tells who worked when: a post carries its publish DAY, no page carries a
//   last change. No row version, no order number, no status, no active flag.
// - No sign that something unpublished exists: a missing part is null or an empty list, with no reason given.
// - A doctor is exactly the public contract of App\Core\Directory. No phone, no document, no status.
// - Every link is a finished address made by the server from named routes, never from the request's host. In a
//   page they are paths of this site ("/bn/blog"); only the head (SiteSeo) holds full addresses, from APP_URL.
//   Two exceptions: the paging of the doctor list (SiteDoctorsPageProps) and `brand.logo_url`, a full address from
//   APP_URL.
// - A moment is an ISO 8601 UTC string, shown in Dhaka time by the kit. A day without a time is YYYY-MM-DD, a
//   Dhaka calendar day, printed as it is (DD/MM/YYYY). Money is whole taka as a number.
// - Text is text: nothing here is HTML and nothing may be printed as HTML. Texts are in the page's language.
// - A key marked `?` may be left out; `| null` means the key is always there and may be empty.
// Component names are the keys of SitePageComponents at the end of this file.
import type { DoctorCardData } from '@/kit/display/doctor-card';
import type { BrandProp, UiPrefs } from '@/types/ui-kit';

// ---------------------------------------------------------------- Shared props (decision 5)

/**
 * What SharedUiProps::forSite() shares on every website page: these five keys and no other, the same for
 * everybody. sessionTimeout, sidebar, notices, stepUp and problem are NOT sent, although the global page type
 * names them: a kit part used on the site must work without them.
 */
export type SiteSharedProps = {
    /** Inertia's own key. Always empty here: no session, so no message is ever carried over (decision 8). */
    errors: Record<string, never>;
    /**
     * Name, logo and colours (FR-ADM-09). `version` is the number of the
     * brand in force; the kit needs it to repaint after a change. It holds no time and no name.
     */
    brand: BrandProp;
    /** From the address (language), the browser's own cookies and the settings; never from a saved account. */
    prefs: UiPrefs;
    /**
     * The same constant for everybody, a signed-in caller too: the kit reads the key. The contract reader cannot
     * see a user put here (it skips a type that is only null), so SiteGroupTest pins this value word for word.
     */
    auth: { user: null; permissions: never[] };
    /** `system.sample_mode`: shows the "Sample data" banner of the kit (decision 30). */
    sampleMode: boolean;
};

// ---------------------------------------------------------------- On every page: frame and head

/** One link of the menu or the footer, in the shape the kit's bars take. */
export type SiteLink = {
    href: string;
    /** A word of lang/json/nav. Never an editor's title: the menu knows its pages (decision 19). */
    labelKey: string;
};

/** One footer column. A column with no link left is not sent. */
export type SiteFooterColumn = { titleKey: string; links: SiteLink[] };

/**
 * The frame around every page, built by SiteProps from SiteLinks (decisions 6, 18, 19, 29). A link to a CMS page
 * is there only while that page is live in this language, a link to another work package's page only when its
 * named route exists; a missing link is left out with no trace, so nobody learns of a coming page.
 */
export type SiteFrame = {
    /** The home page of this language: the logo, and "Home" on the error page. */
    homeHref: string;
    /** The top menu, in order; the phone menu shows the same list. */
    menu: SiteLink[];
    footer: SiteFooterColumn[];
    /**
     * This page in each enabled language, for the language switch (decision 6). A language that is switched off
     * is left out. A page with no live twin points at the other language's home, a topic list at the bare blog,
     * the doctor list at the bare list (what the visitor typed is never put into a link). On an error page both
     * are the homes, never the address that was asked for: every 404 must have the same body (decision 17).
     */
    languageHrefs: { bn?: string; en?: string };
    /** `/app/sign-in`; the same for everybody, the site does not know who is signed in (decision 5). */
    signInHref: string;
    /** "Book a doctor" in the top bar: the doctor list, because no doctor is chosen yet. */
    bookHref: string;
    /** The telephone of our support as an admin typed it; null while there is none. */
    supportPhone: string | null;
};

/** One hreflang line: only a language in which this address is really live (decision 16, alternates). */
export type SiteAlternate = { locale: 'bn' | 'en'; href: string };

/**
 * The head of the page (decisions 11, 12, 14): Blade prints the same value on the first load, the browser keeps it
 * in step after a click. Addresses here are full ones from APP_URL. No query text of a visitor ever stands here.
 */
export type SiteSeo = {
    /** The finished title: the editor's SEO title, else the title of the page. Also the link preview's title. */
    title: string;
    /**
     * The editor's SEO description, else the summary, else built-in words. Never empty. On a doctor's profile the
     * head holds the title and name, the first speciality and built-in words, nothing else: never the bio, the BMDC
     * number, a fee or a free time. Copies of a head stay with other companies after a doctor has left.
     */
    description: string;
    /** The address that counts, without filters or cursor; null on the error page only. */
    canonical: string | null;
    /** The one answer of IndexingRule and the page's own rule; it says nothing about why (decision 12). */
    robots: 'index, follow' | 'noindex, follow' | 'noindex, nofollow';
    /** Empty on the error page and where no twin exists. */
    alternates: SiteAlternate[];
    /** `video.other` is used by the video page, which takes this same type (decision 24). */
    ogType: 'website' | 'article' | 'video.other';
    /** The largest copy of the page's first picture, else the default PNG. A doctor's photo is never used. */
    ogImage: string;
    /**
     * The JSON-LD text, already encoded by SeoJson, or null: on every page without one, and everywhere while
     * `robots` does not say `index`. It may say only what the page shows: Organization and WebSite (name, address,
     * logo), BlogPosting (headline, publish day, brand as publisher, picture, address), FAQPage (the questions).
     * Never a person, a doctor, a rating, a last change (`dateModified`) or a store address.
     */
    structuredData: string | null;
};

// ---------------------------------------------------------------- Pictures and blocks (decisions 16, 31, 32)

/** One small WebP copy: `/media/{file}/{width}`. */
export type SitePictureCopy = { url: string; width: number };

/**
 * A picture that can be shown. The addresses hold the picture's file id, which is its public address (WP-09);
 * the size in KB, the name of the uploaded file and who uploaded it are never sent.
 * Normal: `url` is the largest copy (the original only when no copy exists) and `copies` are all copies, small to
 * large, for srcset. Low data: `url` is the smallest copy when it is small enough, and `copies` is empty.
 */
export type SitePicture = { url: string; copies: SitePictureCopy[] };

/** A piece of text with its marks; `href` was checked on the server (SafeHref) and is checked again when printed. */
export type SiteSpan = {
    text: string;
    marks?: ('bold' | 'italic')[];
    href?: string;
};

export type SiteHeadingBlock = { type: 'heading'; level: 2 | 3; text: string };
export type SiteParagraphBlock = { type: 'paragraph'; spans: SiteSpan[] };
export type SiteListBlock = {
    type: 'list';
    ordered: boolean;
    items: SiteSpan[][];
};
export type SiteFaqBlock = {
    type: 'faq';
    question: string;
    answer: SiteSpan[];
};
export type SiteCalloutBlock = {
    type: 'callout';
    tone: 'info' | 'warning';
    spans: SiteSpan[];
};
export type SiteImageBlock = {
    type: 'image';
    /** Null when there is no picture to show; `missing` says which words stand in its place. */
    url: string | null;
    /** Whole pixels of the original, for the shape of the place it takes; null without a picture or when not stored. */
    width: number | null;
    height: number | null;
    copies: SitePictureCopy[];
    alt: string;
    caption: string | null;
    /**
     * Null while `url` is set. `gone`: the picture was taken back (the site's own words); `alt` is then an empty text
     * and `caption` null: what the picture showed is taken back with it. `low_data`: no copy is small enough for low
     * data (the alt text is printed). The stored `fileId` is never sent as a key of its own.
     */
    missing: 'gone' | 'low_data' | null;
};
export type SiteButtonBlock = { type: 'button'; label: string; href: string };
export type SiteDividerBlock = { type: 'divider' };

/**
 * The blocks of a page as SiteBlocks sends them: the closed set of WP-09, with addresses in place of file ids.
 * Stored blocks must never be passed through: an unknown key of a block is published with it.
 */
export type SiteBlock =
    | SiteHeadingBlock
    | SiteParagraphBlock
    | SiteListBlock
    | SiteFaqBlock
    | SiteCalloutBlock
    | SiteImageBlock
    | SiteButtonBlock
    | SiteDividerBlock;

/**
 * Block type to its props. The contract reader does not look inside a union, so SitePagesContractTest must check
 * each block of each page against the type this map names for it.
 */
export type SiteBlockTypes = {
    heading: SiteHeadingBlock;
    paragraph: SiteParagraphBlock;
    list: SiteListBlock;
    faq: SiteFaqBlock;
    callout: SiteCalloutBlock;
    image: SiteImageBlock;
    button: SiteButtonBlock;
    divider: SiteDividerBlock;
};

// ---------------------------------------------------------------- Shared parts of several pages

/** One question with its answer, from a `faq` block. */
export type SiteQuestion = { question: string; answer: SiteSpan[] };

/** A blog topic: two public words and the address of its list. Never its id, order or active flag (decision 39). */
export type SiteTopic = {
    slug: string;
    /** In the page's language. */
    name: string;
    /** `/bn/blog?topic={slug}`. */
    href: string;
};

/** One post in a list (decisions 18, 22). Its topics are not shown on a card, so they are not sent. */
export type SitePostCard = {
    title: string;
    /** Null: the card shows no summary line. */
    summary: string | null;
    href: string;
    /**
     * The Dhaka day the text shown now went live; a post published again after a correction gets the new day. The day
     * only: the exact time would tell when somebody pressed the button.
     */
    publishedOn: string;
    /**
     * The first picture of the post, for decoration (the page prints an empty alt: the title stands beside it).
     * Null: the post has none, it was taken back, or no copy is small enough for low data; the card has no picture.
     */
    picture: SitePicture | null;
};

/**
 * One doctor in a list, for the one kit card (DoctorCardData, the public contract, decisions 27 to 30). Its `id`
 * is the doctor's public id: the address of the profile is built from it. A null field shows no line, except
 * `nextFreeAt`: null shows "No free time listed", never a guessed time. The doctor's sex is not a field of the card:
 * it is not shown. The list can be filtered by it (FR-BKG-01), with `female` and `male` only.
 */
export type SiteDoctorItem = {
    doctor: DoctorCardData;
    /** The profile on this site. */
    href: string;
};

// ---------------------------------------------------------------- Home (WB-01, decision 18; group A)

/** One service on the home page: its title, its summary and the anchor on the services page. */
export type SiteServiceCard = {
    title: string;
    summary: string | null;
    /** `/bn/services#{slug}`. */
    href: string;
};

/** component `website/home`. A section that is null is not on the page; the order of the sections is fixed. */
export type SiteHomePageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    /** The CMS page `home`; null when it is not live: the page shows the brand name and the kit's tagline. */
    hero: {
        headline: string;
        subline: string | null;
        /** The first image block of the page; null: the hero stands without a photo. */
        picture: (SitePicture & { alt: string }) | null;
    } | null;
    /** The buttons of the hero, always shown; "Sign in" is `site.signInHref`. */
    actions: {
        /** The doctor list; also the "all doctors" link under the doctors. */
        findDoctor: string;
        /** The instant queue once its route exists (WP-12), else null: no button (K6). */
        seeDoctorNow: string | null;
    };
    /** Up to three steps from the first list block of the page `how-it-works`; null when not live or no list. */
    howItWorks: { steps: string[]; href: string } | null;
    /** The first `site.home_services` live services; null when there is none or the setting is 0. */
    services: { items: SiteServiceCard[]; href: string } | null;
    /** The first `site.home_doctors` of the contract's order; empty hides the section, with no reason sent. */
    doctors: SiteDoctorItem[];
    /** The CMS page `perks`; null while it is not live. */
    perks: { title: string; summary: string | null; href: string } | null;
    /** The first `site.home_questions` questions of the first FAQ topic; null when there is none or it is 0. */
    questions: { items: SiteQuestion[]; href: string } | null;
    /** The video list, only while a public video exists in this language; null: no card (decision 24). */
    videosHref: string | null;
    /**
     * Always shown (CR-20). The store address after StoreAddress has checked it again; null shows "Coming soon"
     * and no link, whether the setting is empty or was refused: the page never says which.
     */
    apps: { android: string | null; ios: string | null };
    /** The latest `site.home_posts` posts; null when there is none or the setting is 0. */
    posts: { items: SitePostCard[]; href: string } | null;
};

// ---------------------------------------------------------------- Services, questions, CMS page (group A)

/** component `website/services` (WB-02, decision 20) */
export type SiteServicesPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    /** The CMS page `services`; null when it is not live: the page shows its built-in heading. */
    intro: {
        title: string;
        summary: string | null;
        blocks: SiteBlock[];
    } | null;
    /** Every live service in the editor's order (the order number itself is not sent). Empty: the empty state. */
    services: {
        /** The public word of the address, the anchor of the section. */
        slug: string;
        title: string;
        summary: string | null;
        blocks: SiteBlock[];
    }[];
};

/** component `website/faq` (WB-06, decision 21). The search stays in the browser: nothing typed is sent. */
export type SiteFaqPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    /** One per live `faq` entry that has a question, in the editor's order. Empty: the empty state. */
    topics: { title: string; questions: SiteQuestion[] }[];
};

/** component `website/cms-page` (any live entry of kind `page`, decision 17) */
export type SiteCmsPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    title: string;
    /** The lead sentence under the title; null: no such line. */
    summary: string | null;
    blocks: SiteBlock[];
    /**
     * The doctor sign-up of WP-11, on the page `for-doctors` only and only once its route exists (decision 29);
     * null everywhere else: no button.
     */
    doctorSignUpHref: string | null;
};

// ---------------------------------------------------------------- Blog (WB-07, WB-08, decision 22; group A)

/** component `website/blog` */
export type SiteBlogPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    /** Newest first. Empty: "no posts yet" (a topic in the list always has at least one post). */
    posts: SitePostCard[];
    /** Only topics that have a live post in this language. Empty: no row of topics. */
    topics: SiteTopic[];
    /** The slug of the topic chosen, one of `topics`; null: all posts. An unknown one is a 404, never sent back. */
    currentTopic: string | null;
    /** The bare list: the "All" button of the topics. */
    allHref: string;
    /**
     * The next page with its topic; null on the last page. The cursor inside is the public address word (slug) of
     * the last post of this page and nothing else: never an id, never a time (lead decision T1).
     */
    olderHref: string | null;
    /** The first page with its topic; null on the first page. */
    newestHref: string | null;
};

/**
 * component `website/post`. No author, no last change, no reading count. "Published by" is `brand.name`; the
 * address to copy or share is `seo.canonical`; the summary is not shown here, so it is not sent as a key.
 */
export type SitePostPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    title: string;
    /** The Dhaka day it went live (see SitePostCard). */
    publishedOn: string;
    /** The active topics of the post in the editor's order. Empty: no line of topics. */
    topics: SiteTopic[];
    blocks: SiteBlock[];
    /** The setting `site.health_note_text` in the page's language; always shown under the text. */
    healthNote: string;
};

// ---------------------------------------------------------------- Legal (WB-09, decision 23; group A)

/** component `website/legal-index` */
export type SiteLegalIndexPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    /** The live legal pages in the editor's order. Empty: the group is not shown. */
    pages: { title: string; href: string }[];
    /** The published consent texts for patients, on one page; null when none is published in this language. */
    consent: { titles: string[]; href: string } | null;
};

/** component `website/legal-page` */
export type SiteLegalPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    title: string;
    /**
     * Shows the draft mark and the warning line, on paper too, so that nobody takes the text for final. A newer
     * draft that is only saved never changes it. One known case (plan-WP-09 decision 43): when somebody who may not
     * publish as final schedules a newer text, the mark comes back on the text live now at once, a little early,
     * which is the safe side.
     */
    isDraft: boolean;
    blocks: SiteBlock[];
};

/** component `website/legal-consent`. The texts, never who agreed to them, when, or how many did. */
export type SiteLegalConsentPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    /** The newest published version of each patient text. Empty: the empty state. */
    texts: {
        title: string;
        /** Shown as "Version 2", so that a person can compare it with the text they accepted. */
        version: number;
        /** Plain text, one string for each paragraph. */
        paragraphs: string[];
        /** The rule of the sign-up page (ConsentPages::DRAFT_MARK). */
        isDraft: boolean;
    }[];
};

// ---------------------------------------------------------------- Doctors (WB-04, WB-05, decisions 27 to 30; group B)

/** component `website/doctors` */
export type SiteDoctorsPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    /**
     * In the contract's order. Empty with a filter: "no doctor matches", with a link to clear the filters. Empty
     * without one: "the doctor list is being prepared".
     */
    doctors: SiteDoctorItem[];
    /** The bare list: where the filter form is sent (GET) and what "Clear filters" opens. */
    listHref: string;
    /**
     * The filters in force, validated, to fill the form again; null: not asked. This is the only text of the
     * visitor in any prop. `q` stands here and nowhere else: not in a link, not in the head, not in a redirect.
     * Query names: q, filter[speciality], filter[language], filter[sex], filter[fee_min], filter[fee_max],
     * filter[available_from], cursor.
     */
    filters: {
        q: string | null;
        /** A speciality slug. */
        speciality: string | null;
        /** A language code. */
        language: string | null;
        sex: 'female' | 'male' | null;
        feeMinTaka: number | null;
        feeMaxTaka: number | null;
        /** A Dhaka day, YYYY-MM-DD. */
        availableFrom: string | null;
    };
    /** What the form offers: only what is in use among public doctors. Empty lists while there is no doctor. */
    options: {
        specialities: { slug: string; name: string }[];
        languages: string[];
        sexes: ('female' | 'male')[];
    };
    /** First and last Dhaka day the form accepts: today, and today plus `booking.max_days_ahead`. */
    availableDays: { first: string; last: string };
    /**
     * The contract's two cursors; null: no page on that side. Not finished links, on purpose: a link would have to
     * carry `q`. The page opens `listHref` with `filters` and the cursor. A cursor says nothing about a doctor
     * that is not public.
     */
    previousCursor: string | null;
    nextCursor: string | null;
};

/** One fee row, whole taka, as the fee schedule names it. */
export type SiteDoctorFee = {
    speciality: string;
    kind: 'scheduled' | 'instant' | 'follow_up' | 'report_followup';
    mode: 'video' | 'audio';
    taka: number;
};

/** What the profile shows beyond the card: exactly DoctorProfile of the contract (FR-DOC-07), nothing more. */
export type SiteDoctorDetails = {
    /** Null: no such block. Plain text. */
    bio: string | null;
    /** Empty: the card's `qualificationLine` stands alone. */
    qualifications: {
        degree: string;
        institute: string | null;
        year: number | null;
    }[];
    /** Only fees in force now; a fee that starts later is not sent. Empty: no fee table. */
    fees: SiteDoctorFee[];
};

/** What patients said, without a date, a name or the stars of one of them. `average` has one decimal, such as "4.6". */
export type SiteDoctorReviews = {
    average: string;
    reviews: number;
    words: string[];
};

/**
 * component `website/doctor`. A doctor who is hidden, unknown or not bookable never gets here: all are the one 404.
 * No slots (WP-12), no other doctors.
 */
export type SiteDoctorPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    doctor: DoctorCardData & SiteDoctorDetails;
    /** plan-WP-15 decision 38: null while ratings are switched off (DR-17) and while there are too few. */
    reviews: SiteDoctorReviews | null;
    /** The booking of this doctor once its route exists (WP-12), else `/app`, where a guest meets the sign-in. */
    bookHref: string;
};

// ---------------------------------------------------------------- Error (WB-29, decisions 15 and 41; group 1S)

/**
 * component `website/error`. Only the number: never the address that was asked for, a reason, a topic or a slug, so
 * "not published yet" and "never existed" are the same page. The wait of a 429 is in the Retry-After header.
 * On a 500 or 503 `site` holds the fixed links only (nothing may be read then).
 */
export type SiteErrorPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    status: 404 | 429 | 500 | 503;
};

// ---------------------------------------------------------------- Help (WB-13 and WB-11, plan-WP-15 decisions 32 and 33)

/** component `website/contact`. Nothing of the visitor; `token` is sealed and belongs to nobody. */
export type SiteContactPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    token: string;
    topics: SiteContactTopic[];
    /** Chosen already, from the address; null: nothing is. */
    topic: SiteContactTopic | null;
    /** The public video it is about, when the page was opened from one. */
    video: { id: string; title: string } | null;
    /** Who we are, as an admin typed it (`documents.issuer`). */
    company: {
        name: string | null;
        address: string | null;
        email: string | null;
    };
    phone: string | null;
    sendUrl: string;
    emergencyUrl: string;
    complaintsUrl: string | null;
};

export type SiteContactTopic =
    | 'question'
    | 'complaint'
    | 'shown_in_video'
    | 'my_data'
    | 'other';

/** component `website/emergency`. The place is only what stands in the address. 999 is not here: it stands in the page itself. */
export type SiteEmergencyPageProps = {
    site: SiteFrame;
    seo: SiteSeo;
    helplines: { name: string; number: string; available: string | null }[];
    /** Null: no place was chosen yet. */
    hospitals: SiteHospital[] | null;
    districts: { id: string; name: string }[];
    /** Those of the chosen district. */
    upazilas: { id: string; name: string }[];
    district: string | null;
    upazila: string | null;
};

export type SiteHospital = {
    name: string;
    kind: string;
    phone: string | null;
    address: string | null;
    hasEmergency: boolean;
    lat: string | null;
    lng: string | null;
};

/** Every website component of WP-10 without the videos, and its props: the arbiter for SitePagesContractTest. */
export type SitePageComponents = {
    'website/home': SiteHomePageProps;
    'website/services': SiteServicesPageProps;
    'website/faq': SiteFaqPageProps;
    'website/blog': SiteBlogPageProps;
    'website/post': SitePostPageProps;
    'website/legal-index': SiteLegalIndexPageProps;
    'website/legal-page': SiteLegalPageProps;
    'website/legal-consent': SiteLegalConsentPageProps;
    'website/cms-page': SiteCmsPageProps;
    'website/doctors': SiteDoctorsPageProps;
    'website/doctor': SiteDoctorPageProps;
    'website/error': SiteErrorPageProps;
    'website/contact': SiteContactPageProps;
    'website/emergency': SiteEmergencyPageProps;
};
