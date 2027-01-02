// The props contract of every WP-18 page (plan-WP-18 decision 60), read by a fresh reviewer for
// privacy before a controller or a page is built. Tests\Support\VaultPagesContract is its reader;
// VaultPagesContractTest repeats every field, so a new one needs a change there and a new review.
// The measured values and the alerts (18b) stand at the end. The apps get the same fields through
// schemas of openapi/openapi.yaml: VaultItem for every reader and VaultItemOwn for the own side,
// VaultItemPage, VaultShare, TimelineEntry, UploadOpened, UploadPageKept, UploadOriginalKept, and for
// a doctor SharedPerson, SharedItem and OpenSharedItem.
//
// Rules every type below follows:
// - Every exported type is one object or one list of quoted words, so the test reads every field.
// - Every field says Why the page needs it, Who sees it, and the Basis (a decision "D21" of
//   plan-WP-18, or a rule of the spec). A field without a use in 18a is not here.
// - Who, in these words:
//     own side     = the person, or a manager of their family (VaultRight::isOwnSide);
//     caregiver    = a caregiver whose link holds `vault_all`: reads and uploads;
//     family adult = an adult of a common group with a family share of `vault_all`: reads;
//     readers      = these three; the doctor = one with a live share of that paper.
//   Anybody else gets a 404 and no props.
// - What only the own side may know stands in the ONE group `own`. For a caregiver and a family
//   adult the key is ABSENT, never null and never empty; the page tests ask
//   VaultPagesContract::mismatchesFor() with the viewer. The console types have no such group and no
//   field that may be absent, so no field on a doctor's page differs because a paper was hidden or
//   came from a PDF.
// - A list never says that something was left out: no count of hidden papers, no total, no "3 of 5".
// - The ORDER of a list is fixed here and in VaultPagesContract::ORDER, and the client cannot choose
//   one: its cursor holds the last row's value in plain text and stands in an address. So a list is
//   never sorted by a name or a title, and never by a value that the row does not show (the time of
//   an upload is in no row). Equal values are ordered by the id.
// - The DOCUMENT TITLE (the tab, which stays in the browser history after a sign-out) is one fixed
//   word for the kind of page: never the title of a paper, a person's name or a doctor's name. The
//   name and the title belong in the heading. kit/test/vault-titles.test.tsx looks at every page.
// - A NAME comes from the display-name resolvers (DisplayNamesForKind) without the fallback of
//   AccountDisplayName: where nobody has a name the field is null, never a masked phone number.
// - Every address a page opens or posts to arrives as a prop; the pages never build one. An id
//   stands beside an address only where the body of a request must name it.
// - A file is only ever a signed link that lives `files.url_minutes`. No file id of its own, no
//   file name, no size, no hash.
// - Ids are UUIDv7 and so hold the time a row was made. Accepted (lead, 24 Dec 2026): the upload time
//   says little beside the paper itself.
// - Times are ISO 8601 strings from the server, shown in Dhaka time; a day is `YYYY-MM-DD`.
// - A refusal (VaultProblem) comes back in Inertia's shared `errors`, so no page has a prop for it;
//   only the item page has `problem`, for the PIN of its two step-up actions. No title and no name
//   ever goes into a flash.
// - A JSON write answers with the types of this file and nothing else. Giving up an upload answers
//   204 without a body; every other write of a page is an Inertia visit that goes back or on.
// - The filters of a list stand in the page's own address, as filter[kind], filter[from], filter[to]
//   and cursor (kit/data/list-query.ts); the server does not send them back.
// - A SEARCH WORD is never in an address, neither for a paper (it can name an illness) nor for a
//   doctor (beside the person's id it does the same). It travels in the request header
//   `X-Dorodi-Search`, percent-encoded UTF-8 (encodeURIComponent), 2 to 60 characters after
//   decoding, on the same GET. The page keeps the word in its own state only, not in the address and
//   not in history state, so a reload forgets it and shows an empty box with the whole list. The
//   address of the next page does not carry it: the page sends the header again with the cursor and
//   with a retry. The answer never repeats it. A word that is too short, too long or cannot be
//   decoded comes back in `errors.search`, without the word.
// - The person picker and the menu entry follow the picked person of the shared prop (plan-WP-08). The
//   bar "acting for" does not: on these pages it names the person of the page, `barName`.
import type { CursorMeta } from '@/kit/data/list-query';
import type { AccountStepUp } from '@/types/accounts-pages';
import type { AuthProblem } from '@/types/auth-pages';
import type { HelpNow } from '@/types/booking-pages';

// ---------------------------------------------------------------- Shared shapes

/** App\Modules\Vault\Support\VaultItemKind. */
export type VaultItemKind =
    | 'report'
    | 'image'
    | 'prescription'
    | 'consult_note'
    | 'lab_result'
    | 'discharge'
    | 'other';

/** What a person may choose for an upload (VaultItemKind::choices(), D17). */
export type UploadKind =
    | 'report'
    | 'image'
    | 'prescription'
    | 'discharge'
    | 'other';

/** `timeline_entries_kind_check`; an upload of any kind is a `report` there (D23). */
export type TimelineKind =
    | 'consult'
    | 'prescription'
    | 'report'
    | 'lab_order'
    | 'observation'
    | 'vaccination'
    | 'note';

/** The next page of a list. */
export type VaultListLinks = {
    /** Why: the address of the next page, with the filters and the cursor, never with a search word; null on the last one. Who: as the list. Basis: spec/05 1.5. */
    next: string | null;
};

/** One page of a list: by cursor only, so there is no total. */
export type VaultList<T> = {
    /** Why: the rows. Who: as the list. Basis: D21. */
    data: T[];
    /** Why: "Load more": limit, has_more and next_cursor, counted after the hidden papers were left out. Who: as the list. Basis: D21, spec/05 1.5. */
    meta: CursorMeta;
    /** Why: the same envelope as every list of the project. Who: as the list. Basis: spec/05 1.5. */
    links: VaultListLinks;
};

/** One picture of a paper (ItemPages::links), in reading order. */
export type SignedPage = {
    /** Why: "Page 2 of 5", also for a screen reader. Who: readers; the doctor. Basis: D14. */
    page: number;
    /** Why: keeps the place of a picture that is still loading. Who: readers; the doctor. Basis: D14 (lazy pictures). */
    width: number;
    /** Why: the same. Who: readers; the doctor. Basis: D14. */
    height: number;
    /**
     * Why: the picture. Signed, short-lived, of the reader's own surface; the server asks again on every fetch.
     * Who: readers; the doctor. Basis: D14.
     */
    url: string;
};

// ---------------------------------------------------------------- Patient: the list

/** One paper in the list. No thumbnail (each would be a decrypt), no name of who added it. */
export type VaultItemRow = {
    /**
     * Why: the icon and its word. A paper that was not made by an upload (written by a doctor or the system) is left out for a
     * caregiver and a family adult, on the list and on its own page, until WP-16 and WP-17 add the rule by scope
     * (`consults`, `prescriptions`). Who: readers. Basis: D21, D24.
     */
    kind: VaultItemKind;
    /** Why: what the person called the paper. Who: readers. Basis: D21. */
    title: string;
    /** Why: the day on the paper, a day `YYYY-MM-DD`. Who: readers. Basis: D21. */
    occurredOn: string;
    /** Why: "3 pages". Who: readers. Basis: D21. */
    pageCount: number;
    /** Why: opens the paper. Who: readers. Basis: route GET .../vault/items/{item}. */
    url: string;
};

/** The line above the list: a share asked for no PIN, so it leaves something to see (LiveShareCount). */
export type VaultShareLine = {
    /** Why: "Shared with 2 doctors now"; 0 when none is live. Who: own side. Basis: D41, CR-29. */
    doctorsNow: number;
    /**
     * Why: "A paper was shared with a doctor on DD/MM/YYYY", for 7 days, also after a stop; null when the last share began
     * earlier. Who: own side. Basis: D41, CR-29.
     */
    lastSharedAt: string | null;
};

export type VaultIndexOwnSide = {
    /** Why: the line; null when there is nothing to say. Who: own side. Basis: D41. */
    shareLine: VaultShareLine | null;
    /** Why: opens "My shares", from the line and from the page. Who: own side. Basis: D41, D4. */
    sharesUrl: string;
    /**
     * Why: a report that a lab took back after a doctor had read it does not vanish without a word; no picture of it is left. Empty
     * when there is none. Who: own side. Basis: plan-WP-22 D17.
     */
    withdrawn: WithdrawnPaper[];
};

/** A report that a lab took back. */
export type WithdrawnPaper = {
    /** Why: which paper it was. Who: own side, the doctor who read it. Basis: plan-WP-22 D17. */
    title: string;
    /** Why: who sent it; null = the partner has no name any more. Who: own side, the doctor who read it. Basis: plan-WP-22 D17. */
    lab: string | null;
    /** Why: since when it does not count. Who: own side, the doctor who read it. Basis: plan-WP-22 D17. */
    withdrawnAt: string;
};

/** The same for the doctor, who has to know whose paper it was. */
export type WithdrawnFromDoctor = {
    /** Why: which paper it was. Who: the doctor who read it. Basis: plan-WP-22 D17. */
    title: string;
    /** Why: who sent it; empty = the partner has no name any more. Who: the doctor who read it. Basis: plan-WP-22 D17. */
    lab: string;
    /** Why: since when it does not count. Who: the doctor who read it. Basis: plan-WP-22 D17. */
    withdrawnAt: string;
    /** Why: whose treatment to look at again. Who: the doctor who read it. Basis: plan-WP-22 D17. */
    person: string;
};

/** GET /app/people/{person}/vault. */
export type VaultIndexPageProps = {
    /** Why: whose records these are, in the heading. Display name only. Who: readers. Basis: D21, plan-WP-08 D45. */
    personName: string;
    /**
     * Why: the bar "acting for" names the person of this page, never the one picked on the home page; null = no bar.
     * Who: own side as a family manager, caregiver; null for the own records and a family adult. Basis: D18, plan-WP-08 D2.
     */
    barName: string | null;
    /**
     * Why: the papers, 20 a page, by filter[kind], filter[from], filter[to] and the word in the header X-Dorodi-Search; one
     * that is hidden from the reader is left out without a word. Order: occurredOn, then id, the newest first. Who: readers.
     * Basis: D20, D21, trap 16.
     */
    items: VaultList<VaultItemRow>;
    /** Why: the button "Add"; null for a reader who may not. Who: own side, caregiver (a family adult gets null). Basis: D4. */
    addUrl: string | null;
    /** Why: opens the timeline. Who: readers. Basis: D24. */
    timelineUrl: string;
    /** Why: the measured values. Who: readers. Basis: D29. */
    valuesUrl: string;
    /** Why: the banner "open this message now" while no doctor has answered a dangerous value; null without one, and for a family adult. Who: own side, caregiver. Basis: D36 b. */
    alertUrl: string | null;
    /**
     * Why: the way back for a reader who came from the Family page: the menu leads them to their own records. Who: family
     * adult; null for the own side and a caregiver. Basis: D4.
     */
    familyUrl: string | null;
    /** Why: what only the own side may know. Who: own side; ABSENT for everybody else. Basis: D4, D41. */
    own?: VaultIndexOwnSide;
};

// ---------------------------------------------------------------- Patient: one paper

/** The kept original of a paper that was added as a PDF. */
export type ItemOriginal = {
    /**
     * Why: the download; null = the page says that the original was not kept, or why it waits (`check`).
     * Signed and short-lived. Who: own side. Basis: CR-30, D7, D14.
     */
    url: string | null;
    /** Why: no link because the scanner stands in the way; ABSENT otherwise. Who: own side. Basis: plan-WP-25 D25. */
    check?: 'waiting' | 'refused' | 'unchecked';
};

/** Another paper of this person with the same first page. */
export type ItemDuplicate = {
    /** Why: "This looks the same as <title>". Asked on every opening, never flashed. Who: own side. Basis: D12. */
    title: string;
    /** Why: opens that paper. Who: own side. Basis: D12. */
    url: string;
};

/** Rename, re-date, delete. */
export type ItemChange = {
    /** Why: sent back with a change, so a stale page answers 409 `stale_write`. Who: own side. Basis: D18. */
    version: string;
    /** Why: PATCH { title, kind: UploadKind, occurred_on, version }. Who: own side. Basis: D18. */
    updateUrl: string;
    /** Why: DELETE { version }, after a confirm and the PIN. Who: own side. Basis: D19, D46. */
    deleteUrl: string;
};

/** Hide from everyone but the own side, through the route of WP-08. */
export type ItemHide = {
    /** Why: the body of that route must name the paper. Who: own side. Basis: D20, route POST .../hidden-items. */
    itemId: string;
    /**
     * Why: POST { item_type: 'vault_item', item_id: itemId, hidden_from_user_id: null }, no PIN; the button says that it also
     * ends the shares with doctors. Null = hidden from everyone now. Who: own side. Basis: D20, D43.
     */
    hideUrl: string | null;
    /**
     * Why: DELETE, "Show again", asks the PIN; null = not hidden from everyone. A rule that names one adult stays on the
     * sharing page of WP-08. Who: own side. Basis: D20, step 0 point 6.
     */
    showAgainUrl: string | null;
};

export type VaultItemOwnSide = {
    /** Why: "Added by"; from the resolvers of DisplayNamesForKind, null when none has a name for that login, never a masked phone. Who: own side. Basis: D21, plan-WP-08 D45. */
    uploadedByName: string | null;
    /** Why: the original PDF; null = not added as a PDF, or no longer known: the page says nothing. Who: own side. Basis: CR-30, D7. */
    original: ItemOriginal | null;
    /** Why: the hint about the same file twice; null = no such paper. Who: own side. Basis: D12 (R7). */
    duplicateOf: ItemDuplicate | null;
    /** Why: Edit and Delete; null for a paper that a doctor or the system made. Who: own side. Basis: D18, D19. */
    change: ItemChange | null;
    /** Why: Hide and Show again. Who: own side. Basis: D20. */
    hide: ItemHide;
    /** Why: type the numbers of this paper. Who: own side. Basis: D4, D26. */
    valuesUrl: string;
    /** Why: opens the share form with this paper chosen; null while it is hidden from everyone. Who: own side. Basis: D39, D20 (R18). */
    shareUrl: string | null;
    /** Why: the PIN dialog of Delete and Show again. Who: own side. Basis: D46. */
    stepUp: AccountStepUp;
    /** Why: `step_up_required` or `cooloff_active` of these two, shown once; no personal word. Who: own side. Basis: D46. */
    problem: AuthProblem | null;
};

/**
 * GET /app/people/{person}/vault/items/{item}. A paper that is hidden from the reader, or deleted, is a 404. For fresh links
 * the page reloads `pages` alone; for the original PDF the own side reloads `own` with title, kind and occurredOn: the
 * version in `own` and the words it stands for come from one answer.
 */
export type VaultItemPageProps = {
    /** Why: whose paper this is. Who: readers. Basis: D21. */
    personName: string;
    /**
     * Why: the bar "acting for" names the person of this page, never the one picked on the home page; null = no bar.
     * Who: own side as a family manager, caregiver; null for the own records and a family adult. Basis: D18, plan-WP-08 D2.
     */
    barName: string | null;
    /** Why: the icon and its word; the start value of Edit. A paper not made by an upload is a 404 for a caregiver and a family adult, as in the list. Who: readers. Basis: D17, D24. */
    kind: VaultItemKind;
    /** Why: the heading; the start value of Edit. Who: readers. Basis: D17. */
    title: string;
    /** Why: the day on the paper, `YYYY-MM-DD`. Who: readers. Basis: D17. */
    occurredOn: string;
    /** Why: the paper itself; empty for one without a picture. Who: readers. Basis: D14. */
    pages: SignedPage[];
    /** Why: `files.url_minutes`: the page asks for fresh links one minute earlier, counted from when they arrived. Who: readers. Basis: D14. */
    linkMinutes: number;
    /** Why: the button "Download" for a picture. Who: readers; true for own side and caregiver, false for a family adult. Basis: D14. */
    mayDownload: boolean;
    /** Why: the numbers typed from this paper; empty without any. Who: readers. Basis: D29, D20. */
    values: ValueRow[];
    /** Why: back to the list. Who: readers. Basis: D21. */
    backUrl: string;
    /** Why: what only the own side may know or do. Who: own side; ABSENT for everybody else. Basis: D4, CR-30. */
    own?: VaultItemOwnSide;
};

// ---------------------------------------------------------------- Patient: add a paper

/** The limits the browser keeps to before anything is sent; the server checks each one again. */
export type UploadRules = {
    /** Why: what the file picker offers: `uploads.allowed_types` cut down to what the vault can read. Who: own side, caregiver. Basis: D6, D8, PA-55. */
    accept: ('application/pdf' | 'image/jpeg' | 'image/png')[];
    /** Why: `uploads.max_original_mb`: a larger file is refused before it is read. Who: own side, caregiver. Basis: D10 a. */
    originalMb: number;
    /** Why: `uploads.target_kb` x 1024: the browser aims at 90 % of it. Who: own side, caregiver. Basis: D9, D10 b. */
    targetBytes: number;
    /** Why: UploadLimits::MIN_EDGE_PX, so both sides stop at the same size. Who: own side, caregiver. Basis: D10 d. */
    minEdgePx: number;
    /** Why: `vault.item_max_pages`. Who: own side, caregiver. Basis: D9, route POST .../uploads. */
    maxPages: number;
    /** Why: `vault.pdf_original_max_mb`: above it the page says beforehand that the original is not kept. Who: own side, caregiver. Basis: D7, CR-30. */
    pdfOriginalMb: number;
};

/** GET /app/people/{person}/vault/add. Nothing leaves the device before Confirm (D11). */
export type VaultAddPageProps = {
    /** Why: "This goes into the records of <name>": the person of a paper can never be changed later. Who: own side, caregiver. Basis: D18. */
    personName: string;
    /**
     * Why: the bar "acting for" names the person of this page, never the one picked on the home page; null = no bar.
     * Who: own side as a family manager, caregiver; null for the own records and a family adult. Basis: D18, plan-WP-08 D2.
     */
    barName: string | null;
    /** Why: the limits. Who: own side, caregiver. Basis: D10. */
    rules: UploadRules;
    /** Why: POST { page_count, from_pdf, original_bytes }, answers UploadOpened. Who: own side, caregiver. Basis: D9. */
    openUrl: string;
    /**
     * Why: POST { upload_id, kind: UploadKind, title, occurred_on }, then the page of the new paper. The same POST again finds the
     * paper that is there and asks this reader's right to it first: hidden from them or deleted since = 404. Who: own side,
     * caregiver. Basis: D16.
     */
    saveUrl: string;
    /** Why: Cancel, back to the list. Who: own side, caregiver. Basis: D11. */
    backUrl: string;
};

/** The JSON answer of `openUrl`. */
export type UploadOpened = {
    /** Why: `saveUrl` must name the upload. Who: the login that opened it. Basis: D16. */
    uploadId: string;
    /** Why: POST { page_no, file }, one page a request, answers UploadPageKept. Who: the login that opened it. Basis: D5, D9. */
    pagesUrl: string;
    /** Why: POST { file }, the original PDF, answers UploadOriginalKept; null when the upload is not from a PDF. Who: the login that opened it. Basis: D7. */
    originalUrl: string | null;
    /** Why: DELETE, when the person gives up half-way. Who: the login that opened it. Basis: D9. */
    abandonUrl: string;
};

/** The JSON answer of `pagesUrl`, the same for the first POST of a page and for a second one. */
export type UploadPageKept = {
    /** Why: this page has arrived; the next one can go. Nothing about the stored file. Who: the login that opened it. Basis: D9. */
    page: number;
};

/**
 * The JSON answer of `originalUrl`, the same for the first POST and for a second one. An original that was not kept is a
 * refusal (`pdf_not_kept`), not `false`.
 */
export type UploadOriginalKept = {
    /** Why: the original is kept. No id, no size, no link: a caregiver never gets the original back. Who: the login that opened it. Basis: D7, CR-30. */
    kept: true;
};

// ---------------------------------------------------------------- Patient: the timeline

export type TimelineRow = {
    /** Why: the icon and its word. Who: readers, each kind of row by the scope it needs. Basis: D24. */
    kind: TimelineKind;
    /** Why: the title of the paper, or a fixed word; never free text of a doctor. Who: readers. Basis: D23. */
    title: string;
    /** Why: the day in Dhaka, `YYYY-MM-DD`. Who: readers. Basis: D23. */
    occurredOn: string;
    /** Why: opens the paper; null for an event that has no page yet. Who: readers. Basis: D24. */
    url: string | null;
};

/** GET /app/people/{person}/vault/timeline. */
export type VaultTimelinePageProps = {
    /** Why: whose timeline this is. Who: readers. Basis: D24. */
    personName: string;
    /**
     * Why: the bar "acting for" names the person of this page, never the one picked on the home page; null = no bar.
     * Who: own side as a family manager, caregiver; null for the own records and a family adult. Basis: D18, plan-WP-08 D2.
     */
    barName: string | null;
    /** Why: the events; what the reader may not see is left out without a word. Order: the time of the event (`occurred_at`), then id, the newest first. Who: readers. Basis: D24, D20. */
    entries: VaultList<TimelineRow>;
    /** Why: back to the list. Who: readers. Basis: D21. */
    backUrl: string;
};

// ---------------------------------------------------------------- Patient: my shares

/** How long a share may last. */
export type ShareWindow = {
    /** Why: `vault.share_window_presets`, in hours. The page counts the end from it and sends { ends_at }. Who: own side. Basis: D39, D48. */
    presetHours: number[];
    /** Why: `vault.share_custom_max_hours`: the last end a person may choose. Sent as { ends_at }. Who: own side. Basis: D39, D48. */
    maxHours: number;
};

/** One paper of a live share: one grant (D39). */
export type LiveSharePaper = {
    /** Why: which paper the doctor can open; null when it cannot be named: the row stays, so it can be stopped. Who: own side. Basis: D41. */
    title: string | null;
    /** Why: who allowed it, also while it lives: a second parent, or a young person who took over their record, may never have made this share; null when that person is gone. Who: own side. Basis: D41, CR-29. */
    sharedByName: string | null;
    /** Why: from when, the first day also of a share that was extended. Who: own side. Basis: D41. */
    startedAt: string;
    /** Why: DELETE, stops this one; one tap, no PIN. Who: own side. Basis: D41, D46. */
    stopUrl: string;
    /** Why: POST { ends_at }, a later end; no PIN. Who: own side. Basis: D41, CR-29. */
    extendUrl: string;
};

/** One line: a doctor and one end time. */
export type LiveShareRow = {
    /** Why: who can open the papers, with the title in front ("Dr. ..."), as in the share form; null when that doctor is gone. Who: own side. Basis: D41. */
    doctorName: string | null;
    /** Why: the register number: tells two doctors of one name apart; public; null when that doctor is gone. Who: own side. Basis: D40, D41. */
    doctorNumber: string | null;
    /** Why: until when. Who: own side. Basis: D41. */
    endsAt: string;
    /** Why: what is shared. Who: own side. Basis: D41. */
    papers: LiveSharePaper[];
    /** Why: DELETE, stops everything for this doctor, also under another end time; no PIN. Who: own side. Basis: D41, D46. */
    stopAllUrl: string;
};

/** One line of "Ended in the last 30 days". A share that Extend replaced is not here. */
export type EndedShareRow = {
    /** Why: who could open the papers, with the title in front, as in the share form; null when that doctor is gone. Who: own side. Basis: D41 (M11). */
    doctorName: string | null;
    /** Why: the register number: tells two doctors of one name apart; public; null when that doctor is gone. Who: own side. Basis: D40, D41. */
    doctorNumber: string | null;
    /** Why: which papers; null for one that was deleted since: a deleted paper is on no page. Who: own side. Basis: D41, D19. */
    titles: (string | null)[];
    /** Why: who shared, so a stranger with the unlocked phone leaves a trace; null when that person is gone. Who: own side. Basis: D41 (M11), CR-29. */
    sharedByName: string | null;
    /** Why: from when. Who: own side. Basis: D41. */
    startedAt: string;
    /** Why: the real end: the stop or the last moment, whichever came first. Who: own side. Basis: D41. */
    endedAt: string;
};

/** Papers that kept one later end. */
export type KeptEnd = {
    /** Why: how many papers. Who: own side. Basis: D39. */
    count: number;
    /** Why: the end that holds. Who: own side. Basis: D39. */
    endsAt: string;
};

/** What the server did with the papers that were just shared. */
export type JustShared = {
    /** Why: how many papers have the end that was asked for; 0 = nothing new was shared. Who: own side. Basis: D39. */
    given: number;
    /** Why: papers this doctor could read until later keep that end. Order: the end, the soonest first. Who: own side. Basis: D39. */
    kept: KeptEnd[];
};

/** GET /app/people/{person}/vault/shares: own side only, a 404 for every other reader. */
export type VaultSharesPageProps = {
    /** Why: whose papers are shared. Who: own side. Basis: D41. */
    personName: string;
    /**
     * Why: the bar "acting for" names the person of this page, never the one picked on the home page; null = no bar.
     * Who: own side as a family manager, caregiver; null for the own records and a family adult. Basis: D18, plan-WP-08 D2.
     */
    barName: string | null;
    /** Why: what doctors can open now, one row for a doctor and an end. No cursor. Order: the end, the soonest first, never the name. Who: own side. Basis: D41, PA-59. */
    live: LiveShareRow[];
    /** Why: the trace of a share that ended. No cursor. Order: the end, the newest first. Who: own side. Basis: D41 (M11). */
    ended: EndedShareRow[];
    /** Why: the choices of Extend. Who: own side. Basis: D41, D48. */
    shareWindow: ShareWindow;
    /** Why: the time of the server when it answered: the end of a share counts from it, not from the clock of the device. Who: own side. Basis: D39. */
    now: string;
    /** Why: opens the share form. Who: own side. Basis: D39. */
    newUrl: string;
    /** Why: back to the list. Who: own side. Basis: D21. */
    backUrl: string;
    /** Why: the words after a share follow what the server did, not what the form had chosen; absent when nothing was just shared. Who: own side. Basis: D39. */
    justShared?: JustShared;
};

// ---------------------------------------------------------------- Patient: share with a doctor

/** A paper that can be chosen: active, and not hidden from everyone. */
export type ShareableItemRow = {
    /** Why: `shareUrl` must name the chosen papers. Who: own side. Basis: D39. */
    id: string;
    /** Why: the icon and its word. Who: own side. Basis: D39. */
    kind: VaultItemKind;
    /** Why: to choose the right paper; repeated in the confirm. Who: own side. Basis: D39. */
    title: string;
    /** Why: tells two papers of one title apart, `YYYY-MM-DD`. Who: own side. Basis: D39. */
    occurredOn: string;
};

/** One doctor who can be chosen. */
export type ShareableDoctorRow = {
    /** Why: `shareUrl` must name the doctor. Who: own side. Basis: D39, D40. */
    id: string;
    /** Why: to choose; repeated in the confirm. With the title in front ("Dr. ..."). Who: own side. Basis: D40. */
    name: string;
    /** Why: tells two doctors of one name apart; a public register number. Who: own side. Basis: D40, ShareableDoctor. */
    bmdcNumber: string;
    /** Why: GET, answers DoctorReads for this doctor alone: asked before the confirm, which names the real ends. Who: own side. Basis: D39. */
    readsUrl: string;
};

/** One paper that the chosen doctor can read now. */
export type DoctorReadsRow = {
    /** Why: which of the chosen papers it is. Who: own side. Basis: D39. */
    itemId: string;
    /** Why: a later end stays when the paper is shared again, so the confirm must name it. Who: own side. Basis: D39. */
    endsAt: string;
};

/** The JSON answer of `readsUrl`. */
export type DoctorReads = {
    /** Why: what one doctor can read of this person now; no other doctor. Order: the end, the soonest first. Who: own side. Basis: D39. */
    data: DoctorReadsRow[];
};

/** The JSON answer of `searchUrl`. */
export type ShareableDoctors = {
    /** Why: the doctors whose name holds the word; the answer does not repeat the word. Who: own side. Basis: D40. */
    data: ShareableDoctorRow[];
};

/** GET /app/people/{person}/vault/shares/new[?item={item}]: own side only. No PIN (CR-29), so no `stepUp` here. */
export type VaultShareNewPageProps = {
    /** Why: whose papers go out. Who: own side. Basis: D39. */
    personName: string;
    /**
     * Why: the bar "acting for" names the person of this page, never the one picked on the home page; null = no bar.
     * Who: own side as a family manager, caregiver; null for the own records and a family adult. Basis: D18, plan-WP-08 D2.
     */
    barName: string | null;
    /** Why: the paper the person came from, already ticked; null without one, or when it can no longer be shared. Who: own side. Basis: D39. */
    chosen: ShareableItemRow | null;
    /** Why: the papers to choose from. Order: occurredOn, then id, the newest first. Who: own side. Basis: D39, PA-58. */
    items: VaultList<ShareableItemRow>;
    /** Why: `vault.share_max_items`. Who: own side. Basis: D39, D48. */
    maxItems: number;
    /** Why: the choices of the end. Who: own side. Basis: D39, D48. */
    shareWindow: ShareWindow;
    /** Why: the time of the server when it answered: the end of a share counts from it, not from the clock of the device. Who: own side. Basis: D39. */
    now: string;
    /** Why: GET with 2 to 60 characters of a doctor's name in the header X-Dorodi-Search, never in the address; answers ShareableDoctors. Who: own side. Basis: D40, trap 16. */
    searchUrl: string;
    /** Why: POST { item_ids, doctor_id, ends_at }, after the confirm; no PIN. Who: own side. Basis: D39, CR-29. */
    shareUrl: string;
    /** Why: Cancel, back to "My shares". Who: own side. Basis: D41. */
    backUrl: string;
};

// ---------------------------------------------------------------- Console: shared with me

/** One patient with a live share to this doctor. */
export type SharedPersonRow = {
    /** Why: who shared their papers. Display name only: no age, no number. Who: the doctor. Basis: D42. */
    name: string;
    /** Why: how many papers this doctor can open now; no other is counted. Who: the doctor. Basis: D42 (R19). */
    itemCount: number;
    /** Why: the last end of these shares (DoctorShares::liveUntilSql). Who: the doctor. Basis: D42. */
    endsAt: string;
    /** Why: opens the papers of this patient. Who: the doctor. Basis: route GET /console/shared-records/{person}. */
    url: string;
};

/** GET /console/shared-records. */
export type SharedRecordsIndexPageProps = {
    /** Why: the patients; one whose share ended is not in it. Order: endsAt, the soonest first, then id. Who: the doctor. Basis: D42 (R19). */
    people: VaultList<SharedPersonRow>;
    /** Why: false = this doctor is not approved now (suspended): `people` is empty, and the page says that instead of "nobody shares". It says nothing about whether anybody shares. Sent with every partial reload. Who: the doctor. Basis: D42. */
    mayRead: boolean;
    /** Why: papers this doctor has read and that a lab took back in the last 30 days: a decision may rest on them. Who: the doctor. Basis: plan-WP-22 D17. */
    withdrawn: WithdrawnFromDoctor[];
};

/** One shared paper. */
export type SharedItemRow = {
    /** Why: the icon and its word. Who: the doctor. Basis: D42. */
    kind: VaultItemKind;
    /** Why: which paper to open. Who: the doctor. Basis: D42. */
    title: string;
    /** Why: how old the paper is, `YYYY-MM-DD`. Who: the doctor. Basis: D42. */
    occurredOn: string;
    /** Why: "3 pages". Who: the doctor. Basis: D42, D21. */
    pageCount: number;
    /** Why: opens the paper. Who: the doctor. Basis: route GET .../items/{item}. */
    url: string;
};

/** GET /console/shared-records/{person}: a 404 without a live share, and after its end. */
export type SharedPersonPageProps = {
    /** Why: whose papers these are. Who: the doctor. Basis: D42. */
    personName: string;
    /** Why: the shared papers, and nothing that says there are others. Order: occurredOn, then id, the newest first. Who: the doctor. Basis: D42. */
    items: VaultList<SharedItemRow>;
    /** Why: back to the patients. Who: the doctor. Basis: D42. */
    backUrl: string;
};

/** GET /console/shared-records/{person}/items/{item}: pictures only; a 404 after the end or a stop. */
export type SharedItemPageProps = {
    /** Why: whose paper this is. Who: the doctor. Basis: D42. */
    personName: string;
    /** Why: the icon and its word. Who: the doctor. Basis: D42. */
    kind: VaultItemKind;
    /** Why: the heading. Who: the doctor. Basis: D42. */
    title: string;
    /** Why: how old the paper is, `YYYY-MM-DD`. Who: the doctor. Basis: D42. */
    occurredOn: string;
    /** Why: the paper itself, with links of the console. Who: the doctor. Basis: D42, D14. */
    pages: SignedPage[];
    /** Why: the numbers typed from this paper; empty without any. Who: the doctor. Basis: D29, D42. */
    values: SharedValueRow[];
    /** Why: `files.url_minutes`: the page asks for fresh links in time, and gets a 404 once the share is over. Who: the doctor. Basis: D14. */
    linkMinutes: number;
    /**
     * Why: the known end of the share, counted from the answer so that a wrong clock of the phone does no harm; the page closes
     * then. Sent with every answer, also with fresh links alone. Who: the doctor. Basis: D42.
     */
    secondsLeft: number;
    /** Why: back to the papers of this patient. Who: the doctor. Basis: D42. */
    backUrl: string;
};

// ---------------------------------------------------------------- Measured values and alerts (18b)

/** What became of an alert, for the list of the doctors on duty: AlertResource::state(). */
export type AlertState =
    | 'waiting'
    | 'escalated'
    | 'taken'
    | 'taken_late'
    | 'not_reached'
    | 'closed';

/** App\Modules\Vault\Support\AlertOutcome. */
export type AlertOutcomeWord =
    | 'contacted_patient'
    | 'called_in_app'
    | 'advised_emergency'
    | 'not_reached'
    | 'false_alarm'
    | 'other';

/** `observations.source`. */
export type ValueOrigin =
    | 'report'
    | 'wellness'
    | 'partner_lab'
    | 'doctor'
    | 'ocr';

/** A range with one or two ends. */
export type ValueRange = {
    /** Why: the lower end; null = open. Who: readers; the doctor. Basis: D29. */
    low: string | null;
    /** Why: the upper end; null = open. Who: readers; the doctor. Basis: D29. */
    high: string | null;
};

/** One measured value, for the patient side (ObservationResource::row). */
export type ValueRow = {
    /** Why: the kind of value, in the language of the page. Who: readers. Basis: D29. */
    name: string;
    /** Why: the number as it was typed, never rounded. Who: readers. Basis: D29. */
    number: string;
    /** Why: the one unit of this kind. Who: readers. Basis: D25. */
    unit: string;
    /** Why: the normal range the report prints; null when it prints none. Who: readers. Basis: D29. */
    range: ValueRange | null;
    /** Why: the mark "outside the range", in words and an icon. Who: readers. Basis: D29. */
    isOutsideRange: boolean;
    /** Why: the mark "dangerous value", in words and an icon, with or without an alert. Who: readers. Basis: D29. */
    isDangerous: boolean;
    /** Why: the words beside it when it was not checked, was too old for an alert, or nobody was told; null when there is nothing to say. Who: readers. Basis: D25 d. */
    warning: string | null;
    /** Why: when it was measured. Who: readers. Basis: D29. */
    observedAt: string;
    /** Why: "copied from a report" or "measured at home". Who: readers. Basis: D26, D29. */
    source: ValueOrigin;
    /** Why: the mark "the report for this value was withdrawn"; the value stays until its person checks it. Who: readers. Basis: plan-WP-22 D17. */
    isReportWithdrawn: boolean;
    /** Why: opens this kind through time; null on that page itself. Who: readers. Basis: route GET .../vault/values/{type}. */
    historyUrl: string | null;
    /** Why: opens the report it stands in; null without one the reader may open. Who: readers. Basis: D20, D29. */
    paperUrl: string | null;
    /** Why: DELETE: take a wrong number back; null when this reader may not, or a doctor was shown it. Who: own side; a caregiver for an own one. Basis: D26. */
    deleteUrl: string | null;
};

/** One measured value of a shared paper, for the doctor (ObservationResource::shared). */
export type SharedValueRow = {
    /** Why: the kind of value, in the language of the page. Who: the doctor. Basis: D29, D42. */
    name: string;
    /** Why: the number as it was typed, never rounded. Who: the doctor. Basis: D29, D42. */
    number: string;
    /** Why: the one unit of this kind. Who: the doctor. Basis: D25. */
    unit: string;
    /** Why: the normal range the report prints; null when it prints none. Who: the doctor. Basis: D29, D42. */
    range: ValueRange | null;
    /** Why: the mark "outside the range", in words and an icon. Who: the doctor. Basis: D29. */
    isOutsideRange: boolean;
    /** Why: the mark "dangerous value", in words and an icon, with or without an alert. Who: the doctor. Basis: D29. */
    isDangerous: boolean;
    /** Why: the words beside it when it was not checked, was too old for an alert, or nobody was told; null when there is nothing to say. Who: the doctor. Basis: D25 d. */
    warning: string | null;
    /** Why: when it was measured. Who: the doctor. Basis: D29, D42. */
    observedAt: string;
};

/** One box of the form. */
export type ValueKind = {
    /** Why: the save names it. Who: own side, caregiver. Basis: D25. */
    id: string;
    /** Why: the label of the box. Who: own side, caregiver. Basis: D25. */
    name: string;
    /** Why: stands beside the box. Who: own side, caregiver. Basis: D25. */
    unit: string;
    /** Why: "this box is not for mg/dL"; null when reports print no other unit. Who: own side, caregiver. Basis: D25. */
    otherUnit: string | null;
};

/** The report whose numbers are typed. */
export type ValuesPaper = {
    /** Why: the save names it (vault_item_id). Who: own side. Basis: D26. */
    id: string;
    /** Why: which report. Who: own side. Basis: D26. */
    title: string;
    /** Why: the day on it, the first answer to "when". Who: own side. Basis: D26. */
    occurredOn: string;
};

/** The form for one to ten numbers. */
export type ValuesForm = {
    /** Why: false = "not open yet", said before anything is typed. Who: own side, caregiver. Basis: D48. */
    isOpen: boolean;
    /** Why: goes back with the save. Who: own side, caregiver. Basis: D26. */
    source: 'report' | 'wellness';
    /** Why: the report; null for what was measured at home. Who: own side. Basis: D26. */
    paper: ValuesPaper | null;
    /** Why: the boxes, in the order of the list. Who: own side, caregiver. Basis: D25. */
    kinds: ValueKind[];
    /** Why: how many numbers one save takes. Who: own side, caregiver. Basis: D26. */
    maxValues: number;
    /** Why: the time in Dhaka, `YYYY-MM-DDTHH:MM`: the first answer to "when", not the clock of the device. Who: own side, caregiver. Basis: D26. */
    now: string;
    /** Why: POST { source, vault_item_id, values: [{ type_id, number, observed_at, ref_low, ref_high }], pressure_checked? }; the error `pressure` is a question, and nothing is saved yet. Who: own side, caregiver. Basis: route POST .../vault/values. */
    saveUrl: string;
};

/** A dangerous value, for the side of the patient (AlertResource::patient). */
export type PatientAlert = {
    /** Why: the words of the medical lead for this danger; null once a doctor has answered. Who: own side, caregiver. Basis: D36 c. */
    message: string | null;
    /** Why: a doctor has finished it. Who: own side, caregiver. Basis: D36. */
    isAnswered: boolean;
    /** Why: when; null while it waits. Who: own side, caregiver. Basis: D36. */
    answeredAt: string | null;
    /** Why: which value it is about. Who: own side, caregiver. Basis: D36 c. */
    value: ValueRow;
    /** Why: 999, the helplines and the hospitals near by; a caregiver gets no hospitals. Who: own side, caregiver. Basis: D36 c, BR-10. */
    help: HelpNow;
};

/** What the last save came to. It is there once. */
export type ValuesSaved = {
    /** Why: "3 values saved". Who: own side, caregiver. Basis: D36 a. */
    count: number;
    /** Why: whether a doctor was asked, or none is there now. Who: own side, caregiver. Basis: D36 a, Q4. */
    alert: 'none' | 'asked' | 'escalated';
    /** Why: what else must be said about the saved numbers. Who: own side, caregiver. Basis: D25 d. */
    warnings: string[];
    /** Why: the whole emergency block at once when no doctor is there; null otherwise. Who: own side, caregiver. Basis: D36 a. */
    emergency: PatientAlert | null;
};

/** GET /app/people/{person}/vault/values[?item={item}]. */
export type VaultValuesPageProps = {
    /** Why: whose values these are. Who: readers. Basis: D29. */
    personName: string;
    /** Why: the bar "acting for" names the person of this page; null = no bar. Who: own side as a family manager, caregiver; null for the own records and a family adult. Basis: D18, plan-WP-08 D2. */
    barName: string | null;
    /** Why: the latest value of each kind, in the order of the form. Who: readers. Basis: D29. */
    values: ValueRow[];
    /** Why: null for a reader who may not type. Who: own side, caregiver. Basis: D4, D26. */
    form: ValuesForm | null;
    /** Why: the answer to the save before this page; null on every other visit. Who: own side, caregiver. Basis: D36 a. */
    saved: ValuesSaved | null;
    /** Why: the banner "open this message now" while no doctor has answered a dangerous value; null without one, and for a family adult. Who: own side, caregiver. Basis: D36 b. */
    alertUrl: string | null;
    /** Why: back to the papers. Who: readers. Basis: D29. */
    backUrl: string;
};

/** GET /app/people/{person}/vault/values/{type}. */
export type VaultValueHistoryPageProps = {
    /** Why: whose values these are. Who: readers. Basis: D29. */
    personName: string;
    /** Why: the bar "acting for" names the person of this page; null = no bar. Who: own side as a family manager, caregiver; null for the own records and a family adult. Basis: D18, plan-WP-08 D2. */
    barName: string | null;
    /** Why: which kind of value. Who: readers. Basis: D29. */
    name: string;
    /** Why: one kind through time. Order: observedAt, then id, the newest first. Who: readers. Basis: D29. */
    values: VaultList<ValueRow>;
    /** Why: the banner "open this message now" while no doctor has answered a dangerous value; null without one, and for a family adult. Who: own side, caregiver. Basis: D36 b. */
    alertUrl: string | null;
    /** Why: back to all values. Who: readers. Basis: D29. */
    backUrl: string;
};

/** GET /app/people/{person}/vault/alerts/{alert}: a 404 before it is escalated or answered. */
export type VaultAlertPageProps = {
    /** Why: whom it is about. Who: own side, caregiver. Basis: D36 c. */
    personName: string;
    /** Why: the bar "acting for" names the person of this page; null = no bar. Who: own side as a family manager, caregiver; null for the own records and a family adult. Basis: D18, plan-WP-08 D2. */
    barName: string | null;
    /** Why: the message itself. Who: own side, caregiver. Basis: D36 c. */
    alert: PatientAlert;
    /** Why: on to the values. Who: own side, caregiver. Basis: D36. */
    valuesUrl: string;
};

/** One alert in the list of the doctors on duty: nothing of the person, and no number. */
export type DutyAlertRow = {
    /** Why: the kind of value. Who: the doctor on duty. Basis: D32. */
    name: string;
    /** Why: how long it waits. Who: the doctor on duty. Basis: D32. */
    raisedAt: string;
    /** Why: the word and the icon. Who: the doctor on duty. Basis: D32. */
    state: AlertState;
    /** Why: until it is escalated; null when it is, or is finished. Who: the doctor on duty. Basis: D32, D35. */
    secondsLeft: number | null;
    /** Why: "the app reached nobody: please call". Who: the doctor on duty. Basis: D35. */
    isNobodyTold: boolean;
    /** Why: opens it. Who: the doctor on duty. Basis: route GET /console/critical-alerts/{alert}. */
    url: string;
};

/** GET /console/critical-alerts. */
export type DutyAlertsPageProps = {
    /** Why: which list this is. Who: the doctor on duty. Basis: route table. */
    tab: 'open' | 'closed';
    /** Why: the rows. Order: raisedAt, then id; the open ones longest waiting first, the finished ones newest first. Who: the doctor on duty. Basis: D32. */
    alerts: DutyAlertRow[];
    /** Why: the next page; null on the last one. Who: the doctor on duty. Basis: spec/05 1.5. */
    nextUrl: string | null;
    /** Why: false = this doctor is not on duty now: the list is empty, and the page says that. Sent with every fresh question. Who: the doctor on duty. Basis: D32. */
    isOnDuty: boolean;
};

/** The person a doctor may have to call. */
export type DutyAlertPerson = {
    /** Why: whom it is about; null once the record is erased. Who: the doctor on duty. Basis: D32. */
    name: string | null;
    /** Why: in full years on the day of the measurement. Who: the doctor on duty. Basis: D32. */
    age: number | null;
    /** Why: to judge the number. Who: the doctor on duty. Basis: D32. */
    sex: string | null;
};

/** The value of an alert. */
export type DutyAlertValue = {
    /** Why: the kind of value. Who: the doctor on duty. Basis: D32. */
    name: string;
    /** Why: the number. Who: the doctor on duty. Basis: D32. */
    number: string;
    /** Why: its unit. Who: the doctor on duty. Basis: D32. */
    unit: string;
    /** Why: the normal range of the report; null when it prints none. Who: the doctor on duty. Basis: D32. */
    range: ValueRange | null;
    /** Why: when it was measured. Who: the doctor on duty. Basis: D32. */
    observedAt: string;
    /** Why: copied from a report, or measured at home. There is no link to the report. Who: the doctor on duty. Basis: D32. */
    isFromReport: boolean;
    /** Why: the mark "the report for this value was withdrawn". Who: the doctor on duty. Basis: plan-WP-22 D17. */
    isReportWithdrawn: boolean;
};

/** Who took the alert first. */
export type DutyAlertTaken = {
    /** Why: since when. Who: the doctor on duty. Basis: D32, D33. */
    at: string;
    /** Why: who; null when the name is gone. Who: the doctor on duty. Basis: D32, D33. */
    by: string | null;
};

/** Who has the alert now. */
export type DutyAlertHolder = {
    /** Why: the take-over names whom the page showed (seen_doctor_id); null when this doctor may not take it over. Who: the doctor on duty. Basis: D33. */
    id: string | null;
    /** Why: so two doctors do not call the same patient. Who: the doctor on duty. Basis: D33. */
    name: string | null;
    /** Why: "you have this alert". Who: the doctor on duty. Basis: D33. */
    isYou: boolean;
};

/** One outcome a doctor wrote. */
export type DutyAlertOutcome = {
    /** Why: the word. Who: the doctor on duty. Basis: D34. */
    outcome: AlertOutcomeWord;
    /** Why: what the doctor wrote. Who: the doctor on duty. Basis: D34. */
    note: string | null;
    /** Why: when. Who: the doctor on duty. Basis: D34. */
    at: string;
    /** Why: who. Who: the doctor on duty. Basis: D34. */
    by: string | null;
};

/** GET /console/critical-alerts/{alert}. */
export type DutyAlertPageProps = {
    /** Why: the word and the icon. Who: the doctor on duty. Basis: D32. */
    state: AlertState;
    /** Why: until it is escalated; null when it is, or is finished. Who: the doctor on duty. Basis: D35. */
    secondsLeft: number | null;
    /** Why: since when it waits. Who: the doctor on duty. Basis: D32. */
    raisedAt: string;
    /** Why: since when the patient knows that no doctor has answered. Who: the doctor on duty. Basis: D35. */
    escalatedAt: string | null;
    /** Why: why it was escalated. Who: the doctor on duty. Basis: D35. */
    escalation:
        | 'no_shift'
        | 'not_acknowledged'
        | 'no_outcome'
        | 'not_reached'
        | null;
    /** Why: "the app reached nobody: please call". Who: the doctor on duty. Basis: D35. */
    isNobodyTold: boolean;
    /** Why: whom it is about. Who: the doctor on duty. Basis: D32. */
    person: DutyAlertPerson;
    /** Why: the dangerous value. Who: the doctor on duty. Basis: D32. */
    value: DutyAlertValue;
    /** Why: the last value that joined it while it waited; null when none did. Who: the doctor on duty. Basis: D28, D32. */
    latest: DutyAlertValue | null;
    /** Why: the limits of the danger list this alert was raised by. Who: the doctor on duty. Basis: D32. */
    limits: ValueRange;
    /** Why: null while nobody has it. Who: the doctor on duty. Basis: D32. */
    taken: DutyAlertTaken | null;
    /** Why: null while nobody has it. Who: the doctor on duty. Basis: D32, D33. */
    holder: DutyAlertHolder | null;
    /** Why: every outcome, the oldest first; the last one counts. Who: the doctor on duty. Basis: D34. */
    outcomes: DutyAlertOutcome[];
    /** Why: POST: I take it; null when it is taken. Who: the doctor on duty. Basis: D33. */
    acknowledgeUrl: string | null;
    /** Why: POST { seen_doctor_id }; null when nobody may take it over. Who: the doctor on duty. Basis: D33. */
    takeOverUrl: string | null;
    /** Why: POST { outcome, note }; null when this doctor may not answer. Who: the doctor on duty. Basis: D34. */
    outcomeUrl: string | null;
    /** Why: POST, answers DutyAlertNumber: the number is never in the props. Who: the doctor who has it. Basis: D38. */
    numberUrl: string | null;
    /** Why: POST: the free consult in which they call the patient; null when it is not theirs. Who: the doctor who has it. Basis: plan-WP-19 decision 21. */
    callUrl: string | null;
    /** Why: the question of an emergency access (RL-03). Who: whoever may open one on their shift. Basis: plan-WP-19 decision 22. */
    emergencyUrl: string | null;
    /** Why: back to the list. Who: the doctor on duty. Basis: D32. */
    backUrl: string;
};

/** Whom to call. */
export type CallNumber = {
    /** Why: the number; null when nobody of theirs has one. Who: the doctor who has it. Basis: D38. */
    number: string | null;
    /** Why: "mother's phone": whose number it is. Who: the doctor who has it. Basis: D38. */
    whose: string | null;
    /** Why: the number of the patient, or of somebody of their family. Who: the doctor who has it. Basis: D38. */
    isOwn: boolean;
};

/** The JSON answer of `numberUrl`. */
export type DutyAlertNumber = {
    /** Why: one number, written into both logs. Who: the doctor who has it. Basis: D38. */
    data: CallNumber;
};

/** Every WP-18 Inertia component and its props: the arbiter for the wiring test at stitching. */
export type VaultPageComponents = {
    'patient/vault/index': VaultIndexPageProps;
    'patient/vault/item': VaultItemPageProps;
    'patient/vault/add': VaultAddPageProps;
    'patient/vault/timeline': VaultTimelinePageProps;
    'patient/vault/shares': VaultSharesPageProps;
    'patient/vault/share-new': VaultShareNewPageProps;
    'patient/vault/values': VaultValuesPageProps;
    'patient/vault/value-history': VaultValueHistoryPageProps;
    'patient/vault/alert': VaultAlertPageProps;
    'console/shared-records/index': SharedRecordsIndexPageProps;
    'console/shared-records/person': SharedPersonPageProps;
    'console/shared-records/item': SharedItemPageProps;
    'console/critical-alerts/index': DutyAlertsPageProps;
    'console/critical-alerts/show': DutyAlertPageProps;
};
