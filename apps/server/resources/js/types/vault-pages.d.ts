// The props contract of every WP-18a page (plan-WP-18 decision 60), read by a fresh reviewer for
// privacy before a controller or a page is built. Tests\Support\VaultPagesContract is its reader;
// VaultPagesContractTest repeats every field, so a new one needs a change there and a new review.
// The measured values and the alerts are 18b and are not here. The apps get the same fields through
// the schemas VaultItem, VaultItemPage and VaultShare of openapi/openapi.yaml.
//
// Rules every type below follows:
// - Every field says Why the page needs it, Who sees it, and the Basis (a decision "D21" of
//   plan-WP-18, or a rule of the spec). A field without a use in 18a is not here.
// - Who, in these words:
//     own side     = the person, or a manager of their family (VaultRight::isOwnSide);
//     caregiver    = a caregiver whose link holds `vault_all`: reads and uploads;
//     family adult = an adult of a common group with a family share of `vault_all`: reads;
//     readers      = these three; the doctor = one with a live share of that paper.
//   Anybody else gets a 404 and no props.
// - What only the own side may know stands in the ONE group `own`. For a caregiver and a family
//   adult the key is ABSENT, never null and never empty. The console types have no such group and
//   no field that may be absent, so nothing on a doctor's page differs because a paper was hidden
//   or came from a PDF.
// - A list never says that something was left out: no count of hidden papers, no "3 of 5".
// - Every address a page opens or posts to arrives as a prop; the pages never build one. An id
//   stands beside an address only where the body of a request must name it.
// - A file is only ever a signed link that lives `files.url_minutes`. No file id of its own, no
//   file name, no size, no hash.
// - Times are ISO 8601 strings from the server, shown in Dhaka time; a day is `YYYY-MM-DD`.
// - A refusal (VaultProblem) comes back in Inertia's shared `errors`, so no page has a prop for it;
//   only the item page has `problem`, for the PIN of its two step-up actions. No title and no name
//   ever goes into a flash.
// - The state of a list (kind, dates, search word, cursor) is read from the page's own address by
//   kit/data/list-query.ts; the server does not send it back.
// - The person picker and the acting-for bar read their shared prop (plan-WP-08), not these props.
import type { Paginated } from '@/kit/data/list-query';
import type { AccountStepUp } from '@/types/accounts-pages';
import type { AuthProblem } from '@/types/auth-pages';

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
    /** Why: the icon and its word. Who: readers. Basis: D21. */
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
};

/** GET /app/people/{person}/vault. */
export type VaultIndexPageProps = {
    /** Why: whose records these are, in the heading. Display name only. Who: readers. Basis: D21, plan-WP-08 D45. */
    personName: string;
    /** Why: the papers, 20 a page; one that is hidden from the reader is left out without a word. Who: readers. Basis: D20, D21. */
    items: Paginated<VaultItemRow>;
    /** Why: the button "Add"; null for a reader who may not. Who: own side, caregiver (a family adult gets null). Basis: D4. */
    addUrl: string | null;
    /** Why: opens the timeline. Who: readers. Basis: D24. */
    timelineUrl: string;
    /** Why: what only the own side may know. Who: own side; ABSENT for everybody else. Basis: D4, D41. */
    own?: VaultIndexOwnSide;
};

// ---------------------------------------------------------------- Patient: one paper

/** The kept original of a paper that was added as a PDF. */
export type ItemOriginal = {
    /**
     * Why: the download, with "this file was not checked for viruses"; null = the page says that the original was not kept.
     * Signed and short-lived. Who: own side. Basis: CR-30, D7, D14.
     */
    url: string | null;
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
    /** Why: "Added by"; null when nobody names that login any more. Who: own side. Basis: D21, plan-WP-08 D45. */
    uploadedByName: string | null;
    /** Why: the original PDF; null = not added as a PDF, or no longer known: the page says nothing. Who: own side. Basis: CR-30, D7. */
    original: ItemOriginal | null;
    /** Why: the hint about the same file twice; null = no such paper. Who: own side. Basis: D12 (R7). */
    duplicateOf: ItemDuplicate | null;
    /** Why: Edit and Delete; null for a paper that a doctor or the system made. Who: own side. Basis: D18, D19. */
    change: ItemChange | null;
    /** Why: Hide and Show again. Who: own side. Basis: D20. */
    hide: ItemHide;
    /** Why: opens the share form with this paper chosen; null while it is hidden from everyone. Who: own side. Basis: D39, D20 (R18). */
    shareUrl: string | null;
    /** Why: the PIN dialog of Delete and Show again. Who: own side. Basis: D46. */
    stepUp: AccountStepUp;
    /** Why: `step_up_required` or `cooloff_active` of these two, shown once; no personal word. Who: own side. Basis: D46. */
    problem: AuthProblem | null;
};

/**
 * GET /app/people/{person}/vault/items/{item}. A paper that is hidden from the reader, or deleted, is a 404. For fresh links
 * the page reloads `pages` alone; for the original PDF the own side reloads `own`.
 */
export type VaultItemPageProps = {
    /** Why: whose paper this is. Who: readers. Basis: D21. */
    personName: string;
    /** Why: the icon and its word; the start value of Edit. Who: readers. Basis: D17. */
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
    /** Why: the limits. Who: own side, caregiver. Basis: D10. */
    rules: UploadRules;
    /** Why: POST { page_count, from_pdf, original_bytes }, answers UploadOpened. Who: own side, caregiver. Basis: D9. */
    openUrl: string;
    /** Why: POST { upload_id, kind: UploadKind, title, occurred_on }, then the page of the new paper. Who: own side, caregiver. Basis: D16. */
    saveUrl: string;
    /** Why: Cancel, back to the list. Who: own side, caregiver. Basis: D11. */
    backUrl: string;
};

/** The JSON answer of `openUrl`. */
export type UploadOpened = {
    /** Why: `saveUrl` must name the upload. Who: the login that opened it. Basis: D16. */
    uploadId: string;
    /** Why: POST { page_no, file }, one page a request. Who: the login that opened it. Basis: D5, D9. */
    pagesUrl: string;
    /** Why: POST { file }, the original PDF; null when the upload is not from a PDF. Who: the login that opened it. Basis: D7. */
    originalUrl: string | null;
    /** Why: DELETE, when the person gives up half-way. Who: the login that opened it. Basis: D9. */
    abandonUrl: string;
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
    /** Why: the events, the newest first; what the reader may not see is left out without a word. Who: readers. Basis: D24, D20. */
    entries: Paginated<TimelineRow>;
    /** Why: back to the list. Who: readers. Basis: D21. */
    backUrl: string;
};

// ---------------------------------------------------------------- Patient: my shares

/** How long a share may last. */
export type ShareWindow = {
    /** Why: `vault.share_window_presets`, in hours. Sent as { hours }. Who: own side. Basis: D39, D48. */
    presetHours: number[];
    /** Why: `vault.share_custom_max_hours`: the last end a person may choose. Sent as { ends_at }. Who: own side. Basis: D39, D48. */
    maxHours: number;
};

/** One paper of a live share: one grant (D39). */
export type LiveSharePaper = {
    /** Why: which paper the doctor can open; null when it cannot be named: the row stays, so it can be stopped. Who: own side. Basis: D41. */
    title: string | null;
    /** Why: DELETE, stops this one; one tap, no PIN. Who: own side. Basis: D41, D46. */
    stopUrl: string;
    /** Why: POST { hours } or { ends_at }, a later end; no PIN. Who: own side. Basis: D41, CR-29. */
    extendUrl: string;
};

/** One line: a doctor and one end time. */
export type LiveShareRow = {
    /** Why: who can open the papers; null when that doctor is gone. Who: own side. Basis: D41. */
    doctorName: string | null;
    /** Why: until when. Who: own side. Basis: D41. */
    endsAt: string;
    /** Why: what is shared. Who: own side. Basis: D41. */
    papers: LiveSharePaper[];
    /** Why: DELETE, stops everything for this doctor, also under another end time; no PIN. Who: own side. Basis: D41, D46. */
    stopAllUrl: string;
};

/** One line of "Ended in the last 30 days". A share that Extend replaced is not here. */
export type EndedShareRow = {
    /** Why: who could open the papers. Who: own side. Basis: D41 (M11). */
    doctorName: string | null;
    /** Why: which papers; null for one that was deleted since: a deleted paper is on no page. Who: own side. Basis: D41, D19. */
    titles: (string | null)[];
    /** Why: who shared, so a stranger with the unlocked phone leaves a trace; null when that person is gone. Who: own side. Basis: D41 (M11), CR-29. */
    sharedByName: string | null;
    /** Why: from when. Who: own side. Basis: D41. */
    startedAt: string;
    /** Why: the real end: the stop or the last moment, whichever came first. Who: own side. Basis: D41. */
    endedAt: string;
};

/** GET /app/people/{person}/vault/shares: own side only, a 404 for every other reader. */
export type VaultSharesPageProps = {
    /** Why: whose papers are shared. Who: own side. Basis: D41. */
    personName: string;
    /** Why: what doctors can open now, by doctor and end. Who: own side. Basis: D41, PA-59. */
    live: LiveShareRow[];
    /** Why: the trace of a share that ended, the newest end first. Who: own side. Basis: D41 (M11). */
    ended: EndedShareRow[];
    /** Why: the choices of Extend. Who: own side. Basis: D41, D48. */
    shareWindow: ShareWindow;
    /** Why: opens the share form. Who: own side. Basis: D39. */
    newUrl: string;
    /** Why: back to the list. Who: own side. Basis: D21. */
    backUrl: string;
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

/** One row of the JSON answer { data: ShareableDoctorRow[] } of `searchUrl`. */
export type ShareableDoctorRow = {
    /** Why: `shareUrl` must name the doctor. Who: own side. Basis: D39, D40. */
    id: string;
    /** Why: to choose; repeated in the confirm. With the title in front ("Dr. ..."). Who: own side. Basis: D40. */
    name: string;
    /** Why: tells two doctors of one name apart; a public register number. Who: own side. Basis: D40, ShareableDoctor. */
    bmdcNumber: string;
};

/** GET /app/people/{person}/vault/shares/new[?item={item}]: own side only. No PIN (CR-29), so no `stepUp` here. */
export type VaultShareNewPageProps = {
    /** Why: whose papers go out. Who: own side. Basis: D39. */
    personName: string;
    /** Why: the paper the person came from, already ticked; null without one, or when it can no longer be shared. Who: own side. Basis: D39. */
    chosen: ShareableItemRow | null;
    /** Why: the papers to choose from. Who: own side. Basis: D39, PA-58. */
    items: Paginated<ShareableItemRow>;
    /** Why: `vault.share_max_items`. Who: own side. Basis: D39, D48. */
    maxItems: number;
    /** Why: the choices of the end. Who: own side. Basis: D39, D48. */
    shareWindow: ShareWindow;
    /** Why: GET ?q= (2 to 60 characters of a doctor's name), answers ShareableDoctorRow. Who: own side. Basis: D40. */
    searchUrl: string;
    /** Why: POST { item_ids, doctor_id, hours } or { ..., ends_at }, after the confirm; no PIN. Who: own side. Basis: D39, CR-29. */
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
    /** Why: the patients; one whose share ended is not in it. Who: the doctor. Basis: D42 (R19). */
    people: Paginated<SharedPersonRow>;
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
    /** Why: the shared papers, and nothing that says there are others. Who: the doctor. Basis: D42. */
    items: Paginated<SharedItemRow>;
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
    /** Why: `files.url_minutes`: the page asks for fresh links in time, and gets a 404 once the share is over. Who: the doctor. Basis: D14. */
    linkMinutes: number;
    /** Why: back to the papers of this patient. Who: the doctor. Basis: D42. */
    backUrl: string;
};

/** Every WP-18a Inertia component and its props: the arbiter for the wiring test at stitching. */
export type VaultPageComponents = {
    'patient/vault/index': VaultIndexPageProps;
    'patient/vault/item': VaultItemPageProps;
    'patient/vault/add': VaultAddPageProps;
    'patient/vault/timeline': VaultTimelinePageProps;
    'patient/vault/shares': VaultSharesPageProps;
    'patient/vault/share-new': VaultShareNewPageProps;
    'console/shared-records/index': SharedRecordsIndexPageProps;
    'console/shared-records/person': SharedPersonPageProps;
    'console/shared-records/item': SharedItemPageProps;
};
