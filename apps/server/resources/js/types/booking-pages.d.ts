// The props contract of every page of WP-12a, and the answers of its API (plan-WP-12, step 1). A fresh
// reviewer reads it for privacy before a page is built. Tests\Support\BookingPagesContract is its
// reader; each page test compares what its controller really sends with the type of this file.
//
// Rules every type below follows:
// - Every exported type is one object or one list of quoted words, so a test can read every field.
// - Every field says Why the page needs it, Who sees it, and the Basis (a decision "D21" of
//   plan-WP-12, or a rule of the spec). Who, in these words:
//     side   = the person, a manager of their family, a caregiver whose link holds `bookings`;
//     reader = somebody the bookings were only shared with: reads and never writes (D2);
//     doctor = the doctor of the booking, in the states of D6 only;
//     office = staff with the key `booking.bookings.read_office` (D46).
//   Anybody else gets a 404 and no props.
// - What only the side may know stands in the ONE group `own` of the page of a booking: the form, the
//   voice note, the consent, move, cancel and pay. For a reader the key is ABSENT, never null.
// - Every address a page opens or posts to arrives as a prop, or it is null and the button is not
//   shown. A page never builds one. An id stands beside an address only where the body of a request
//   must name it.
// - A consult that the person hid from this viewer (plan-WP-08 decision 18) is not in the list, and its page, form, recording and
//   every write answer the same 404 as an unknown id, also for the caregiver who booked it. BookingAccess holds it: `visible()`
//   for a list, `find()` and `openAs...()` for one. No notice about it goes to that viewer. A reader sees only what was
//   confirmed at least once.
// - The ticked signs are never sent back to a page. Three fields tell something of the outcome: `clearUntil`, `dangerCheckId` and
//   `leftUrl`. All three come only from a check of THIS login, `leftUrl` only on the visit right after the tick and never from
//   an older row, and nobody learns from any answer that somebody else ticked a sign (D8, D11).
// - No health word goes into an address, a title of a document, a flash, a log or a notice. The
//   DOCUMENT TITLE is one fixed word for the kind of page: never a name and never a doctor.
// - Money is whole taka as an integer. A moment is ISO 8601 in UTC, a day is YYYY-MM-DD in Dhaka.
//   Every price, share and time a page shows is worked out by the server; the browser compares nothing.
// - `version` goes back with a write as it came. An old one is 409 `stale_write` and the page is
//   visited again.
// - A refusal of an Action (BookingProblem) comes back in Inertia's shared `errors` under the field
//   named at the write below, with words from `booking_errors`; so no page has a prop for it.
// - `booking_errors`, `booking` (states, types, reasons, answers of a payment) are the lead's words.
// - The person picker and the acting-for bar read their shared prop (plan-WP-08), not these props.
// - A list goes by cursor, 20 rows, and says neither a total nor that something was left out. A cursor is readable text in an
//   address: it holds the value the list is sorted by and the id of the row, never a name and never a value that is not on the
//   row. My consults, the day of a doctor and the office go by the start of the consult; doctors by the order of the directory.
// - The history of the browser is encrypted for every page (config/inertia.php), so nothing of a form comes back with the Back
//   button after signing out. No page of this file turns that off.
// - A NAME is the name somebody gave, or null: never a masked phone in its place.
import type { DoctorCardData } from '@/kit/display/doctor-card';
import type { CursorMeta } from '@/kit/data/list-query';
import type { NoShowBlock } from './queue-pages';

// ---------------------------------------------------------------- Shared words

/** App\Modules\Booking\Enums\BookingStatus; the word is `booking.status.<value>`. */
export type BookingStatus =
    | 'pending_payment'
    | 'confirmed'
    | 'in_queue'
    | 'assigned'
    | 'in_call'
    | 'completed'
    | 'cancelled'
    | 'rescheduled'
    | 'no_show_patient'
    | 'no_show_doctor'
    | 'expired';

export type BookingMode = 'video' | 'audio';

/** The word is `booking.label.<value>` (FR-BKG-13). */
export type BookingLabel = 'first' | 'follow_up' | 'bmdc_follow_up';

/** App\Modules\Booking\Enums\RefundReason; the word is `booking.refund.reason.<value>`. */
export type RefundReason =
    | 'patient_cancel'
    | 'doctor_unavailable'
    | 'office_cancel'
    | 'instant_queue_timeout'
    | 'queue_left'
    | 'hold_expired_paid'
    | 'doctor_no_show'
    | 'patient_no_show'
    | 'call_not_enough'
    | 'consent_refused'
    | 'call_not_started';

/** Where the money of a cancel goes (`bookings.refund_to`). */
export type RefundTo = 'original_method' | 'wallet';

export type Coverage = 'covered' | 'not_covered' | 'area_unknown';

/** `danger_sign_checks.continued_to`, as far as WP-12a can say it. */
export type LeftTo = 'left';

export type QuestionType = 'text' | 'long_text' | 'choice';

/** `given`: a yes is stored. `due`: this viewer ticks before paying. `later`: a caregiver without `consult_on_behalf`. */
export type ConsentState = 'given' | 'due' | 'later';

/** App\Modules\Booking\Contracts\PaymentStep. */
export type PayKind = 'redirect';

export type BookingTab = 'upcoming' | 'past';

export type ActedByWhom =
    | 'viewer'
    | 'patient'
    | 'helper'
    | 'office'
    | 'doctor'
    | 'system';

/** What the doctor's side did when the doctor could not come, as the patient's side meets it. */
export type DoctorActedKind = 'offer' | 'new_doctor' | 'new_time' | 'cancelled';

/** Why nothing can be done any more on the page "the doctor cannot come". */
export type CannotComeClosed = 'by_the_hour' | 'not_open' | 'too_late';

export type DoctorOutAction = 'cancel' | 'pass' | 'reschedule';

export type PatientDecision =
    | 'pending'
    | 'accepted'
    | 'declined'
    | 'lapsed'
    | 'not_needed';

/**
 * App\Modules\Accounts\Enums\PhoneOf: the person's own login, else a manager of the family, else who booked while that right
 * still stands.
 */
export type PhoneOf = 'patient' | 'manager' | 'booker';

// ---------------------------------------------------------------- Shared shapes

/** The addresses of a list. */
export type BookingListLinks = {
    /** Why: "Load more": the next page with its filters and cursor; null on the last one. Who: as the list. Basis: spec/05 1.5. */
    next: string | null;
};

/** One page of a list. */
export type BookingListPage<T> = {
    /** Why: the rows. Who: as the list. Basis: spec/05 1.5. */
    data: T[];
    /** Why: limit, has_more and next_cursor. Who: as the list. Basis: spec/05 1.5. */
    meta: CursorMeta;
    /** Why: the envelope of every list of the project. Who: as the list. Basis: spec/05 1.5. */
    links: BookingListLinks;
};

/** Somebody to call. Exactly what Support\Actions\EmergencyHelp gives. */
export type HelpLine = {
    /** Why: the key of the row. Who: everybody. Basis: D9. */
    id: string;
    /** Why: its name in Bangla. Who: everybody. Basis: FR-NTF-07. */
    nameBn: string;
    /** Why: its name in English. Who: everybody. Basis: FR-NTF-07. */
    nameEn: string;
    /** Why: the number to call. Who: everybody. Basis: FR-NTF-07. */
    number: string;
    /** Why: "day and night"; null when nobody wrote it. Who: everybody. Basis: FR-NTF-07. */
    available: string | null;
};

/** Where to go. Exactly what Support\Actions\EmergencyHelp gives. */
export type HelpHospital = {
    /** Why: the key of the row. Who: everybody. Basis: D9. */
    id: string;
    /** Why: its name in Bangla. Who: everybody. Basis: FR-NTF-08. */
    nameBn: string;
    /** Why: its name in English. Who: everybody. Basis: FR-NTF-08. */
    nameEn: string;
    /** Why: government, private or clinic. Who: everybody. Basis: FR-NTF-08. */
    kind: string;
    /** Why: the number to call before going. Who: everybody. Basis: FR-NTF-08. */
    phone: string | null;
    /** Why: how to find it. Who: everybody. Basis: FR-NTF-08. */
    address: string | null;
    /** Why: those with an emergency room stand first and say so. Who: everybody. Basis: FR-NTF-08. */
    hasEmergency: boolean;
    /** Why: "open in maps". Who: everybody. Basis: FR-NTF-08. */
    lat: string | null;
    /** Why: the same. Who: everybody. Basis: FR-NTF-08. */
    lng: string | null;
};

/** 999, the helplines, the hospitals of one place. It comes WITH the page, so it shows whatever fails later (D11). */
export type HelpNow = {
    /** Why: 999. Who: everybody. Basis: BR-10. */
    number: string;
    /** Why: who to call. Who: everybody. Basis: D9. */
    helplines: HelpLine[];
    /** Why: where to go. Empty when no place is known. Who: everybody. Basis: D9. */
    hospitals: HelpHospital[];
};

/** One question of the danger check. What a tick leads to is the server's (D7), so it is not here. */
export type DangerSignRow = {
    /** Why: the answer names it. Who: side. Basis: D7. */
    id: string;
    /** Why: the question in Bangla. Who: side. Basis: FR-BKG-11. */
    labelBn: string;
    /** Why: the question in English. Who: side. Basis: FR-BKG-11. */
    labelEn: string;
};

/** The published list for the age and the sex of the person. */
export type DangerList = {
    /** Why: goes back with the answer, so an answer to an old list is seen. Who: side. Basis: D7. */
    version: string;
    /** Why: the questions, in their order. Who: side. Basis: FR-BKG-11. */
    signs: DangerSignRow[];
};

/** One time that can be sold now (FreeSlots). */
export type FreeTime = {
    /** Why: the booking names it. Who: side. Basis: D12. */
    id: string;
    /** Why: the time. Who: side. Basis: D12. */
    startsAt: string;
    /** Why: how long it takes. Who: side. Basis: D12. */
    endsAt: string;
    /** Why: video, audio or both. Who: side. Basis: FR-BKG-02. */
    modes: BookingMode[];
};

/** One day of the picker. */
export type FreeDay = {
    /** Why: the day in Dhaka. Who: side. Basis: BR-12. */
    day: string;
    /** Why: "3 free", or a day that cannot be picked. Who: side. Basis: FR-BKG-04. */
    free: number;
};

/** The doctor of a booking in one line. No fee and no next free time: this is not an offer. */
export type BookedDoctor = {
    /** Why: who it is, without the title; null for an erased doctor. Who: side; reader; office. Basis: FR-BKG-02. */
    name: string | null;
    /** Why: the title before the name. Who: side; reader; office. Basis: FR-BKG-02. */
    title: string | null;
    /** Why: the small photo; null when there is none. Who: side; reader; office. Basis: FR-DOC-07. */
    photoSmallUrl: string | null;
    /**
     * Why: the registration number stands wherever a doctor is shown. Who: side; reader; office. Basis: FR-DOC-07.
     */
    bmdcNumber: string | null;
    /** Why: the field of the booking, in the language of the page. Who: side; reader. The office gets null. Basis: D46. */
    speciality: string | null;
};

/** What every page about one booking shows at its top. */
export type BookingFacts = {
    /** Why: what the patient says on the phone ("BK-000123"). Who: side; reader; office. Basis: spec/02 bookings.number. */
    number: string;
    /** Why: with whom. Who: side; reader; office. Basis: FR-BKG-02. */
    doctor: BookedDoctor;
    /** Why: when; null only for a booking of the instant queue. Who: all. Basis: FR-BKG-02. */
    startsAt: string | null;
    /** Why: until when. Who: all. Basis: FR-BKG-02. */
    endsAt: string | null;
    /** Why: video or audio. Who: all. Basis: FR-BKG-02. */
    mode: BookingMode;
    /** Why: first or follow-up. Who: all. Basis: FR-BKG-13. */
    label: BookingLabel;
    /** Why: its state. Who: all. Basis: D21. */
    status: BookingStatus;
    /** Why: the price agreed, kept whatever a fee does later. Who: side; reader; office. Basis: D18, CR-26. */
    feeTaka: number;
    /** Why: which health worker made it with the patient; absent when nobody helped. Who: all. Basis: WP-24 D24. */
    helpedBy?: string;
};

/** Where the money that goes back is: how much is not worked out yet, a second person has to agree, on its way, arrived, or none goes back. */
export type RefundState =
    | 'not_yet'
    | 'second_person'
    | 'on_its_way'
    | 'given_back'
    | 'nothing';

/** The money that goes back, read from the refunds and never worked out from a share. For the side and the office: a reader is not told of it. */
export type RefundLine = {
    /** Why: "we are checking how much comes back", "on its way", "given back". Who: side; office. Basis: WP-13 D20 to 23. */
    state: RefundState;
    /** Why: "you get back 250 of 500 taka"; null while `not_yet` or `second_person`: no sum is promised that may still change. Who: side; office. Basis: D29. */
    taka: number | null;
    /** Why: how much of it goes into the wallet. Who: side; office. Basis: WP-13 D23. */
    walletTaka: number;
    /** Why: what paid an open amount of this booking, beside `taka`. Who: side; office. Basis: WP-13 D27. */
    nettedTaka: number;
    /** Why: why it is owed; null for money the office gave back without a cancel. Who: side; office. Basis: D29. */
    reason: RefundReason | null;
    /** Why: when it was decided. Who: side; office. Basis: D29. */
    decidedAt: string;
};

/** The rules this booking was sold with (RuleSnapshot), never today's settings. */
export type CancelRules = {
    /** Why: "cancel 24 hours before: everything back". Who: side. Basis: D29. */
    fullRefundHours: number;
    /** Why: "later: half". Basis points. Who: side. Basis: D29. */
    lateRefundBp: number;
    /** Why: "in the last 6 hours: nothing, and the time cannot be moved". Who: side. Basis: CR-36. */
    lastHours: number;
    /** Why: "you can move it twice". Who: side. Basis: D28. */
    maxMoves: number;
    /** Why: "a doctor now" has no start to count hours from, so these rules take the place of all above. Null: an appointment. Who: side. Basis: D29. */
    line: LineRules | null;
};

/** What comes back to whoever leaves the line for "a doctor now", in basis points. */
export type LineRules = {
    /** Why: "before a doctor takes you: everything". Who: side. Basis: D29. */
    beforeDoctorBp: number;
    /** Why: "after that: half". Who: side. Basis: D29. */
    afterDoctorBp: number;
    /** Why: "if no doctor comes: everything". Who: side. Basis: D37. */
    noDoctorBp: number;
};

// ---------------------------------------------------------------- The form, the voice, the consent (group C)

/** One choice of a question. */
export type IntakeOption = {
    /** Why: the answer names it. Who: side; doctor. Basis: D27. */
    id: string;
    /** Why: the choice in Bangla. Who: side; doctor. Basis: D27. */
    labelBn: string;
    /** Why: the choice in English. Who: side; doctor. Basis: D27. */
    labelEn: string;
};

/** One question of the published template. */
export type IntakeQuestion = {
    /** Why: the answer names it. Who: side; doctor. Basis: D27. */
    id: string;
    /** Why: which field to draw. Who: side; doctor. Basis: D27. */
    type: QuestionType;
    /** Why: the question in Bangla. Who: side; doctor. Basis: D27. */
    labelBn: string;
    /** Why: the question in English. Who: side; doctor. Basis: D27. */
    labelEn: string;
    /** Why: "what is wrong" must be answered. Who: side; doctor. Basis: D27. */
    required: boolean;
    /** Why: the choices; empty for a text. Who: side; doctor. Basis: D27. */
    options: IntakeOption[];
};

/** One answer, by the id of its question. A question without an answer has no row. */
export type IntakeAnswer = {
    /** Why: which question. Who: side; doctor. Basis: D27. */
    question: string;
    /** Why: what was written, or the id of the choice. HEALTH DATA, encrypted at rest. Who: side; doctor. Never reader, never office. Basis: D6, D27. */
    answer: string;
};

/** What this viewer wrote for this person in a booking that ran out unpaid. Nobody else is ever offered it. */
export type EarlierWords = {
    /** Why: fills the new form when the viewer says so; nothing is saved before that. Who: the login that wrote it. Basis: D27. */
    answers: IntakeAnswer[];
    /** Why: "you wrote this at 10:02". Who: the login that wrote it. Basis: D27. */
    writtenAt: string;
};

/**
 * PUT `saveUrl` with { answers: { [question]: string }, version } and the header X-Inertia; goes back (303).
 * Refusals: errors.answers.<question>, errors.form (`intake_closed`, `stale_write`). An old `version` goes back to the form like any
 * other refusal: what was typed stays in the boxes, `answers` and `version` are the saved ones, and the next save is the viewer's word.
 */
export type IntakeStep = {
    /** Why: the questions of the template the form was begun with, or of the published one. Who: side. Basis: D27. */
    questions: IntakeQuestion[];
    /** Why: what was written so far; empty before the first save. Who: side. Basis: D27. */
    answers: IntakeAnswer[];
    /** Why: two tabs that save at once: the second is told. Null before the first save, and sent back as null. Who: side. Basis: D27. */
    version: string | null;
    /** Why: saves; null from the start of the consult on. Who: side. Basis: D27. */
    saveUrl: string | null;
    /** Why: nobody types it twice because the ten minutes were over; only while this form was never saved, else null. Who: the login that wrote it. Basis: D27. */
    earlier: EarlierWords | null;
};

/** A stored recording. */
export type VoiceNote = {
    /** Why: plays it: a signed link that lives `files.url_minutes`; the access is asked again at every play. Null while `check` is there. Who: side; doctor. Basis: D24. */
    url: string | null;
    /** Why: no address because the scanner stands in the way; ABSENT otherwise. Who: side; doctor. Basis: plan-WP-25 D25. */
    check?: 'waiting' | 'refused' | 'unchecked';
    /** Why: how long it is. Read by the server from the file. Who: side; doctor. Basis: D24. */
    seconds: number;
    /** Why: when it was recorded. Who: side; doctor. Basis: D24. */
    recordedAt: string;
};

/**
 * POST `uploadUrl` with one file `recording` (a new one takes the place of the old one); DELETE `removeUrl`. Both go back (303).
 * Refusals in errors.recording: `voice_not_sound`, `voice_too_long`, `voice_too_big`, `intake_closed`.
 */
export type VoiceStep = {
    /** Why: the recording that is stored; null without one. Who: side. Basis: D24. */
    note: VoiceNote | null;
    /** Why: the recorder stops there. Who: side. Basis: D24 (`intake.voice_note.max_seconds`). */
    maxSeconds: number;
    /** Why: told before an upload that would be refused. Who: side. Basis: D24 (`intake.voice_note.max_mb`). */
    maxMb: number;
    /** Why: saves; null from the start of the consult on. Who: side. Basis: D24. */
    uploadUrl: string | null;
    /** Why: takes it away; null without a recording or from the start on. Who: side. Basis: D24. */
    removeUrl: string | null;
    /** Why: "record it again": THIS login sent a recording in a booking of this person that ran out, and it is not taken over. Who: side with the form. Basis: D24, D27. */
    earlierGone: boolean;
};

/** The published text, in the one language it was read in. */
export type ConsentText = {
    /** Why: goes back with the yes. Who: side. Basis: D25. */
    version: number;
    /** Why: the language shown, stored with the yes. Who: side. Basis: D25. */
    locale: string;
    /** Why: its title. Who: side. Basis: D25. */
    title: string;
    /** Why: the words the yes is to. Who: side. Basis: D25. */
    body: string;
};

/**
 * POST `giveUrl` with { consent: true, version, shown_locale }; goes back (303). Built by the lead.
 * Refusals: errors.version (`consent_text_changed`), errors.form (`consult_already_begun`).
 */
export type ConsentStep = {
    /** Why: tick, "said yes", or "the patient says yes at the start of the call". Who: side. Basis: D25, RL-16 d. */
    state: ConsentState;
    /** Why: the text to read; null when `later`, or when no text is published in this language (then nobody can pay). Who: side. Basis: D25. */
    text: ConsentText | null;
    /** Why: gives the yes; null unless `due`. Who: side. Basis: D25. */
    giveUrl: string | null;
};

/**
 * GET `url`: the page with the sum (`patient/payments/pay`, types/payment-pages.d.ts). Nothing is paid from the steps.
 */
export type PayStep = {
    /** Why: how it is paid; one way today. Who: side. Basis: D23. */
    kind: PayKind;
    /** Why: leads to paying; null for a caregiver without the scope `payments`, who is told that the patient pays. Who: side. Basis: route table. */
    url: string | null;
};

// ---------------------------------------------------------------- Move and cancel (group B)

/**
 * POST `url` with { slot_id, version }; goes back (303). Refusals: errors.slot (`slot_taken`, `time_clash`, `own_doctor`), errors.form
 * (`too_late_to_move`, `no_moves_left`, `not_open_any_more`, `stale_write`). Another day is a partial visit of the same
 * page with ?day=YYYY-MM-DD.
 */
export type MoveOffer = {
    /** Why: moves; null when it is too late or no move is left. Who: side. Basis: D28. */
    url: string | null;
    /** Why: "you can move it once more"; null while the doctor cannot come, where a move does not count. Who: side. Basis: D28, D31. */
    movesLeft: number | null;
    /** Why: "until 18 Jan, 9:00"; null while the doctor cannot come. Who: side. Basis: D28. */
    until: string | null;
    /** Why: the day that is shown. Who: side. Basis: D12. */
    day: string;
    /** Why: the days of the picker. Who: side. Basis: D12. */
    days: FreeDay[];
    /** Why: the free times of the SAME doctor on that day, of the same type only. Who: side. Basis: D28. */
    times: FreeTime[];
};

/**
 * POST `url` with { share_bp (as shown, null for an unpaid one), refund_to (only when `asksRefundTo`), version }; goes to the
 * page of the booking (303). Refusals in errors.form: `share_changed`, `too_late_to_cancel`, `not_open_any_more`, `stale_write`;
 * in errors.let_go: null was sent and it is paid.
 */
export type CancelOffer = {
    /** Why: cancels. Who: side. Basis: D29, D30. */
    url: string;
    /** Why: goes back as it was shown, so nobody gets less than they saw. Null for an unpaid booking: nothing is owed. Who: side. Basis: D29. */
    shareBp: number | null;
    /** Why: "you get back 250 of 500 taka", before the button. Null for an unpaid booking. Who: side. Basis: D29. */
    shareTaka: number | null;
    /** Why: an open amount of this booking that is paid with it first; it is not in `shareTaka`. Who: side. Basis: WP-13 D27. */
    dueTaka: number;
    /** Why: "card or bKash" or "wallet" is asked in the same dialog. Who: side. Basis: D29 (`refunds.destination`). */
    asksRefundTo: boolean;
    /** Why: the money goes back to the login that paid, whoever cancels: "into your wallet" is said to nobody else. Without a name: nameless, or two logins paid. Null for an unpaid booking. Who: side. Basis: WP-13 T12. */
    paidBy: ActedBy | null;
};

/** Who did something with the booking (FR-ACC-04: acting for somebody can be seen). */
export type ActedBy = {
    /** Why: "you", "Rahima", "Karim for Rahima", "our office", or by itself. Who: side; office. Basis: FR-ACC-04. */
    who: ActedByWhom;
    /** Why: the name of the patient or of who helped; null without a name, for the viewer, a member of staff and the system. Who: side; office. Basis: FR-ACC-04. */
    name: string | null;
};

/**
 * Who else reads the form and hears the recording. Only the person and a manager of the family are told; a caregiver does not
 * learn who the other caregivers are. The words are `booking.readers.line`.
 */
export type OtherReaders = {
    /** Why: "Karim can read this too". Never empty. Somebody without a name stands as `booking.readers.nameless`. Who: the person; a manager. Basis: D6. */
    names: string[];
    /** Why: "because they may book for Rahima"; null without a name. Who: the person; a manager. Basis: D6. */
    personName: string | null;
};

/** One earlier time of this booking. */
export type EarlierTime = {
    /** Why: the time it had. Who: side; reader; office. Basis: D28. */
    from: string;
    /** Why: the time it got. Who: side; reader; office. Basis: D28. */
    to: string;
    /** Why: when it was moved. Who: side; reader; office. Basis: D28. */
    movedAt: string;
    /** Why: a move because the doctor could not come does not count. Who: side; reader; office. Basis: D28. */
    doctorCouldNotCome: boolean;
};

// ---------------------------------------------------------------- Group A: find

/**
 * patient/booking/start: is this area covered, then the danger check, then on to the doctors.
 * POST `checkUrl` with { version, signs: string[], doctor? }: nothing ticked goes on to `nextUrl` (303), a tick goes to the
 * emergency page (303). Refusals: errors.dangerCheck (`danger_list_changed`: the page is visited again with the new list).
 * 429 (`danger_check`), 500 and no connection: the page shows `help`, which it already holds.
 */
export type BookingStartPage = {
    /** Why: the bar "acting for", from the person in the address and never from the picked one (BookingParts::nameInBar()); null for the own person and a reader: pass the null on to the layout. Who: side; reader. Basis: FR-ACC-04. */
    barName: string | null;
    /** Why: "booking opens soon" before anything is picked. Who: side. Basis: D23. */
    bookingOpen: boolean;
    /** Why: "we do not serve this area yet" before anything is picked. Who: side. Basis: D13, G20. */
    coverage: Coverage;
    /** Why: the words of the setting `coverage.outside_text` in the language of the page; null while the area is covered. Who: side. Basis: D13, PA-20. */
    outsideText: string | null;
    /** Why: puts the area right; null for a viewer who may not change the profile. Who: side. Basis: FR-ACC-02. */
    profileUrl: string | null;
    /** Why: the sign-up text of this person must be accepted first; null when it is current, or when `consentWaits` says why there is no link. Who: side. Basis: FR-ACC-06. */
    consentUrl: string | null;
    /** Why: new terms wait, and this viewer may not agree to them: the sentence `booking.consent_waits` in place of the link; null when they are current or `consentUrl` is there. Who: side. Basis: FR-ACC-06. */
    consentWaits: string | null;
    /** Why: the questions; null when the list cannot be read: then 999 and "continue" (D10). Who: side. Basis: D7, D10. */
    dangerList: DangerList | null;
    /**
     * Why: the answer that still counts, so nobody ticks twice in half an hour. Null means: there is none, or it does not count any
     * more, or it ended in an emergency. The page says the same words in all three cases and never which one it is. A sign ticked later for this person, by whichever login, ends it too. Who: side. Basis: D8, D11.
     */
    clearUntil: string | null;
    /** Why: judges the answer. Who: side. Basis: D7. */
    checkUrl: string;
    /** Why: where a clear check leads: the doctors, or the times of the doctor picked on the website; null when no list can be read and the person has to wait: 999 stands there, and never why. Who: side. Basis: route table, D8, D10. */
    nextUrl: string | null;
    /** Why: the doctor picked on the website goes with the answer; null without one. Who: side. Basis: route table. */
    doctorId: string | null;
    /** Why: goes with the answer when "a doctor now" sent the person here, and leads back there; else null. Who: side. Basis: D40. */
    to: 'instant' | null;
    /** Why: the emergency page, always one tap away. Who: side. Basis: BR-10. */
    emergencyUrl: string;
    /** Why: 999 and the helplines, whatever fails. A caregiver without `act_for` gets no hospitals: they would tell where the person lives. Who: side. Basis: D9, D11. */
    help: HelpNow;
};

/** One upazila whose hospitals can be shown. */
export type HelpPlace = {
    /** Why: goes into ?upazila= of this page. Who: side. Basis: route table. */
    id: string;
    /** Why: its name in Bangla. Who: side. Basis: FR-NTF-08. */
    nameBn: string;
    /** Why: its name in English. Who: side. Basis: FR-NTF-08. */
    nameEn: string;
};

/**
 * patient/booking/emergency: after a tick, or by the button. POST `leftUrl` with { to: 'left' } goes home (303): with that check
 * there is no way into a booking (D8). Nothing here says what was ticked.
 */
export type BookingEmergencyPage = {
    /** Why: the bar "acting for", from the person in the address and never from the picked one (BookingParts::nameInBar()); null for the own person and a reader: pass the null on to the layout. Who: side; reader. Basis: FR-ACC-04. */
    barName: string | null;
    /** Why: 999 and the helplines, always, first and at once; the hospitals of the place, none without one. Who: side. Basis: D9. */
    help: HelpNow;
    /**
     * Why: which place is shown: the one asked for, else the home of the person. Null when neither is known, and for a caregiver
     * without the scope `act_for` until a place was picked (BookingAccess::homeArea()): then the picker stands open. The page does not
     * say which of the two it is. Who: side. Basis: D9.
     */
    place: HelpPlace | null;
    /** Why: this login ticked the sign and a duty doctor is there: "talk to a duty doctor", under 999 and the hospitals; else null. Who: the login that ticked. Basis: D40, FL-07. */
    doctorNowUrl: string | null;
    /** Why: the names for the picker of another place (the public area list). Who: side. Basis: FR-NTF-08. */
    areasUrl: string;
    /** Why: "I am safe" writes that they left. Only on the visit right after the own tick, never from an older check; else null. Who: side. Basis: FL-07 step 6. */
    leftUrl: string | null;
    /** Why: home. Who: side. Basis: FL-07 step 6. */
    homeUrl: string;
};

/** One doctor of the list. */
export type BookableDoctor = {
    /** Why: the same card as on the website. Who: side. Basis: FR-BKG-01. */
    doctor: DoctorCardData;
    /** Why: opens the times. Who: side. Basis: route table. */
    timesUrl: string;
};

/** One field of medicine of the filter. */
export type SpecialityChoice = {
    /** Why: goes into the header X-Dorodi-Filter as `speciality=<slug>`, never into the address. Who: side. Basis: FR-BKG-01. */
    slug: string;
    /** Why: its name in the language of the page. Who: side. Basis: FR-BKG-01. */
    name: string;
};

/**
 * patient/booking/doctors: the shared directory (DoctorDirectoryQuery). The address holds the id of a person, so neither the
 * SEARCH WORD nor the FIELD OF MEDICINE ever stands in it: a shared phone keeps its history and a server its logs. The word
 * travels in the header X-Dorodi-Search, the field in X-Dorodi-Filter (`speciality=<slug>`), both percent-encoded UTF-8, and a
 * reload forgets both. `links.next` holds the cursor only: the page sends both headers again with it, and no reader of the cursor
 * can tell the field or the word from it. Type, language and free day may stand in the address.
 */
export type BookingDoctorsPage = {
    /** Why: the bar "acting for", from the person in the address and never from the picked one (BookingParts::nameInBar()); null for the own person and a reader: pass the null on to the layout. Who: side; reader. Basis: FR-ACC-04. */
    barName: string | null;
    /** Why: the doctors on the list now. Who: side. Basis: FR-BKG-01. */
    doctors: BookingListPage<BookableDoctor>;
    /** Why: the filter. Who: side. Basis: FR-BKG-01. */
    specialities: SpecialityChoice[];
    /** Why: "booking opens soon". Who: side. Basis: D23. */
    bookingOpen: boolean;
    /** Why: "Dr. Haque asked you to see a doctor of this field", with the field chosen: an agreed referral to any doctor of it, named by its id in the address; null otherwise. Who: the person and a manager of the family. Basis: D43. */
    referral: FieldReferral | null;
    /** Why: back to the questions when no clear check counts any more; null while one counts or no list is published. Who: side. Basis: D8. */
    checkUrl: string | null;
    /** Why: 999 and the hospitals, one tap away. Who: side. Basis: BR-10. */
    emergencyUrl: string;
};

/** What a scheduled consult at this time costs, by type; null = not sold. */
export type ConsultPrices = {
    /** Why: the price beside the choice, sent back as `fee_shown_taka`. Who: side. Basis: D18. */
    video: number | null;
    /** Why: the same. Who: side. Basis: D18. */
    audio: number | null;
};

/**
 * One time that can be sold now, with its own price: a doctor with two fields of medicine has two prices, and the time says which
 * field it is for. A type without a price is not in `modes`; a time without a type is not in the list.
 */
export type PricedTime = {
    /** Why: the booking names it. Who: side. Basis: D12. */
    id: string;
    /** Why: the time. Who: side. Basis: D12. */
    startsAt: string;
    /** Why: how long it takes. Who: side. Basis: D12. */
    endsAt: string;
    /** Why: video, audio or both. Who: side. Basis: FR-BKG-02. */
    modes: BookingMode[];
    /** Why: the price beside the choice. Who: side. Basis: D18. */
    prices: ConsultPrices;
};

/**
 * patient/booking/times: one doctor, one day. POST `bookUrl` with { slot_id, mode, fee_shown_taka, danger_check_id }; goes to
 * the page of the new booking (303). Built by the lead. Another day is a partial visit with ?day=YYYY-MM-DD.
 * Refusals: errors.slot (`slot_taken`, `time_clash`, `own_doctor`; the partial visit after it brings the times of today again), errors.fee
 * (`price_changed`), errors.dangerCheck (`danger_check_due`), errors.area (`outside_coverage`), errors.form (`consent_due`,
 * `payments_not_open`), errors.unpaid (`too_many_unpaid`, both reasons: the way on is `bookingsUrl`).
 */
export type BookingTimesPage = {
    /** Why: the bar "acting for", from the person in the address and never from the picked one (BookingParts::nameInBar()); null for the own person and a reader: pass the null on to the layout. Who: side; reader. Basis: FR-ACC-04. */
    barName: string | null;
    /** Why: whom this is about. Who: side. Basis: FR-BKG-02. */
    doctor: DoctorCardData;
    /** Why: the day that is shown. Who: side. Basis: D12. */
    day: string;
    /** Why: the days of the picker, up to `booking.max_days_ahead`. Who: side. Basis: D12. */
    days: FreeDay[];
    /** Why: the free times of that day. Who: side. Basis: D12. */
    times: PricedTime[];
    /** Why: "we keep the time for 10 minutes". Who: side. Basis: D16. */
    holdMinutes: number;
    /** Why: why this person has no time with this doctor at all (the doctor is the patient or acts for them), in words; then no time is sent. Only the doctor reads the reason, everybody else a neutral sentence. Who: side. Basis: D50. */
    ownDoctor: string | null;
    /** Why: "Dr. Haque asked you to see this doctor": the referral this booking will belong to; null without one the person agreed to. Who: the person and a manager of the family. Basis: D43. */
    referral: ReferralNote | null;
    /** Why: books; null while booking is not open, the area is not covered, the check is due or `ownDoctor` speaks. Who: side. Basis: D13. */
    bookUrl: string | null;
    /** Why: the clear check of THIS login that counts now (DangerGate::clearCheck()), sent with the booking; null without one, whatever the reason. Who: side. Basis: D8. */
    dangerCheckId: string | null;
    /** Why: where too many unpaid bookings are paid or let go: the list of the person whose unpaid booking of THIS login runs out first, else of this person. Who: side. Basis: D17. */
    bookingsUrl: string;
    /** Why: back to the first page: area, terms, danger questions. Who: side. Basis: D8, D13. */
    startUrl: string;
    /** Why: back to the doctors. Who: side. Basis: route table. */
    doctorsUrl: string;
    /** Why: 999 and the hospitals, one tap away. Who: side. Basis: BR-10. */
    emergencyUrl: string;
};

// ---------------------------------------------------------------- Group C: the steps before paying

/** patient/booking/steps: GET P/bookings/{booking} while the booking waits for its payment. For the side only: a reader gets `show`. */
export type BookingStepsPage = {
    /** Why: the bar "acting for", from the person in the address and never from the picked one (BookingParts::nameInBar()); null for the own person and a reader: pass the null on to the layout. Who: side; reader. Basis: FR-ACC-04. */
    barName: string | null;
    /** Why: what is being paid for. Who: side. Basis: FR-BKG-02. */
    booking: BookingFacts;
    /** Why: the clock runs to this moment. Who: side. Basis: D16. */
    payBy: string;
    /** Why: money for it is looked at, until then at the latest; no clock and nothing to pay meanwhile. Who: side. Basis: WP-13 D15. */
    checkedUntil: string | null;
    /** Why: the clock counts by the time of the server, not of the phone. Who: side. Basis: D16. */
    serverNow: string;
    /** Why: one line above form and recorder when somebody else can read them; null when nobody can or the viewer is a caregiver. Who: side. Basis: D6. */
    readers: OtherReaders | null;
    /** Why: tell the doctor why; null when `formClosed` says why not. Who: side. Basis: D27. */
    intake: IntakeStep | null;
    /** Why: or say it; null when `formClosed` says why not. Who: side. Basis: D24. */
    voice: VoiceStep | null;
    /** Why: why form and recording are closed to a caregiver with an older agreement, and what to do (BookingParts::formClosed()); null when they are open. Who: side. Basis: D6. */
    formClosed: string | null;
    /** Why: the rules before paying, as they stand on this booking. Who: side. Basis: D29. */
    rules: CancelRules;
    /** Why: the yes to the consult. Who: side. Basis: D25. */
    consent: ConsentStep;
    /** Why: pay. Who: side. Basis: D23. */
    pay: PayStep;
    /** Why: let the time go now. Who: side. Basis: D30. */
    cancel: CancelOffer;
    /** Why: the clock is over: the times of the same doctor again. Who: side. Basis: D16. */
    timesUrl: string;
    /** Why: 999 and the hospitals, one tap away. Who: side. Basis: BR-10. */
    emergencyUrl: string;
};

// ---------------------------------------------------------------- Group B: my consults

/** What only the side may know of a row. */
export type BookingRowOwn = {
    /** Why: "pay before 10:12"; null unless it waits for a payment. Who: side. Basis: D16. */
    payBy: string | null;
    /** Why: money for it is looked at, until then at the latest; meanwhile nobody is asked to pay. Who: side. Basis: WP-13 D15. */
    checkedUntil: string | null;
};

/** One consult of the list. */
export type BookingRow = {
    /** Why: number, doctor, time, type, state, price. Who: side; reader. Basis: FR-BKG-02. */
    booking: BookingFacts;
    /** Why: "your doctor cannot come" stands on the row. Who: side; reader. Basis: D31. */
    doctorCannotCome: boolean;
    /** Why: "did not take place" in place of "cancelled". Never why: that stands on the page, for whoever may know it. Who: side; reader. Basis: WP-24 D24. */
    callNotHeld: boolean;
    /** Why: opens it. Who: side; reader. Basis: route table. */
    url: string;
    /** Why: what only the side may know. ABSENT for a reader. Who: side. Basis: D2. */
    own?: BookingRowOwn;
};

/** patient/booking/list. Coming: soonest first. Past: newest first. The tab is ?tab= of the page. */
export type BookingListViewPage = {
    /** Why: the bar "acting for", from the person in the address and never from the picked one (BookingParts::nameInBar()); null for the own person and a reader: pass the null on to the layout. Who: side; reader. Basis: FR-ACC-04. */
    barName: string | null;
    /** Why: which tab is shown. Who: side; reader. Basis: route table. */
    tab: BookingTab;
    /** Why: the consults. Who: side; reader. Basis: FR-BKG-02. */
    bookings: BookingListPage<BookingRow>;
    /** Why: "book a consult"; null for a reader. Who: side. Basis: D2. */
    bookUrl: string | null;
    /** Why: the way to the referrals and how many wait; null when there is none. Who: the person and a manager of the family. Basis: D43. */
    referrals: ReferralCount | null;
};

/** What only the side may know and do. ABSENT for a reader. */
export type BookingOwnPart = {
    /** Why: goes back with move and cancel. Who: side. Basis: D28. */
    version: string;
    /** Why: "booked by Karim". Who: side. Basis: FR-ACC-04. */
    bookedBy: ActedBy;
    /** Why: "moved by Karim": the last move; null when it was never moved. Who: side. Basis: FR-ACC-04. */
    movedBy: ActedBy | null;
    /** Why: "cancelled by Karim"; null when it is not cancelled. Who: side. Basis: FR-ACC-04. */
    cancelledBy: ActedBy | null;
    /** Why: money for it is still looked at, until then at the latest, also after the kept time is over; null for a consult that is paid. Who: side. Basis: WP-13 D15. */
    checkedUntil: string | null;
    /** Why: what is owed back; null when nothing was decided. Who: side. Basis: D29. */
    refund: RefundLine | null;
    /** Why: another time; null when the state allows none. Who: side. Basis: D28. */
    move: MoveOffer | null;
    /** Why: cancel, with the result before the button; null from the start of the consult on. Who: side. Basis: D30. */
    cancel: CancelOffer | null;
    /** Why: the waiting page of "a doctor now", while the patient stands in the line or has a doctor; else null. Who: side. Basis: D38. */
    waitUrl: string | null;
    /** Why: what the doctor's side did and the patient has not answered. Who: side. Basis: WP-19 D16 to D18. */
    doctorActed: DoctorActed | null;
    /** Why: the rules it was sold with, beside move and cancel. Somebody who only reads cannot cancel and needs none. Who: side. Basis: D29. */
    rules: CancelRules;
    /** Why: one line above form and recorder when somebody else can read them; null when nobody can or the viewer is a caregiver. Who: side. Basis: D6. */
    readers: OtherReaders | null;
    /** Why: read or change the form; null for a booking that ended before it had one, and when `formClosed` says why. Who: side. Basis: D27. */
    intake: IntakeStep | null;
    /** Why: hear or change the recording; null for a booking that ended without one, and when `formClosed` says why. Who: side. Basis: D24. */
    voice: VoiceStep | null;
    /** Why: why form and recording are closed to a caregiver with an older agreement, and what to do (BookingParts::formClosed()); null when they are open. Who: side. Basis: D6. */
    formClosed: string | null;
    /** Why: the yes; null when the booking ended before it was given. Who: side. Basis: D25. */
    consent: ConsentStep | null;
    /** Why: "book again" after a cancel, a lost time or an old consult; null while this one is to come. Who: side. Basis: D22. */
    bookAgainUrl: string | null;
    /** Why: the way into the call; null while it is not paid, when it is over and while calls are switched off. A page of its own with its own headers: a plain link. Who: side. Basis: WP-16 D8. */
    callUrl: string | null;
    /** Why: why this login may not join the call that there is, and who can; null otherwise. Who: side. Basis: FR-ACC-06. */
    callClosed: string | null;
    /** Why: the page of the recording, also when its time is over, for there they may ask for it; null: there is none. Who: side. Basis: WP-16 29. */
    recordingUrl: string | null;
    /** Why: "how was it?" while a review can be given, and the review that is there; null otherwise. Who: side, no caregiver. Basis: WP-15 D35. */
    reviewUrl: string | null;
};

/** One line on the page of the booking. It says that the doctor could not come, never why. */
export type DoctorActed = {
    /** Why: another doctor is offered, has it already, another time, or a cancel. Who: side. Basis: WP-19 D19. */
    kind: DoctorActedKind;
    /** Why: opens patient/booking/new-doctor; null for a cancel, where nothing is left to answer. Who: side. Basis: WP-19 D17. */
    url: string | null;
};

/** What a dearer doctor costs more, and how it can be paid. The wallet pays first. */
export type PassOffer = {
    /** Why: goes back with the answer: a yes is to this offer and to no other. Who: side. Basis: WP-19 D17. */
    id: string;
    /** Why: until when. Who: side. Basis: WP-19 D16 (`pass.decision_minutes`). */
    until: string;
    /** Why: the clock counts by the server. Who: side. Basis: WP-19 D17. */
    serverNow: string;
    /** Why: what it costs more. Who: side. Basis: CR-26. */
    differenceTaka: number;
    /** Why: what the wallet pays of it. 0 for whoever may not pay. Who: side. Basis: WP-13 D32. */
    walletTaka: number;
    /** Why: what is left after the wallet: paid now, or owed. Who: side. Basis: WP-13 D32. */
    leftTaka: number;
    /** Why: "pay later" is offered only where a due is allowed. Who: side. Basis: FR-PAY-11. */
    dueAllowed: boolean;
    /** Why: a payment for it is being looked at, until then at the latest: nobody is asked for money twice. null for whoever may not pay. Who: side with `payments`. Basis: WP-13 D15, D32. */
    checkedUntil: string | null;
    /** Why: says yes; null for whoever may not pay for this person, and while a payment is looked at. Who: side with `payments`. Basis: route table. */
    acceptUrl: string | null;
    /** Why: says no; it costs nothing. Who: side. Basis: WP-19 D17. */
    declineUrl: string;
};

/** The text of the consent to the new doctor. Beside an offer it goes with the yes, after a pass it is given alone. */
export type NewDoctorConsent = {
    /** Why: goes back with the yes. Who: side. Basis: D25. */
    version: number;
    /** Why: the language shown, stored with the yes. Who: side. Basis: D25. */
    locale: string;
    /** Why: its title. Who: side. Basis: D25. */
    title: string;
    /** Why: the words the yes is to. Who: side. Basis: D25. */
    body: string;
    /** Why: gives it alone; null beside an offer. Who: side. Basis: WP-19 D16. */
    giveUrl: string | null;
};

/**
 * patient/booking/new-doctor (PA-37, WB-32): the doctor could not come, and what the patient's side can say to it. Never the reason: it
 * may be an illness of the doctor. Answered or over, the address leads to the page of the booking.
 */
export type NewDoctorPage = {
    /** Why: the bar "acting for"; null for the own person. Who: side. Basis: FR-ACC-04. */
    barName: string | null;
    /** Why: which of the three pages. Never `cancelled`. Who: side. Basis: WP-19 D16 to D18. */
    kind: DoctorActedKind;
    /** Why: goes back with a cancel. Who: side. Basis: D28. */
    version: string;
    /** Why: the consult as it stands now. Who: side. Basis: FR-BKG-02. */
    booking: BookingFacts;
    /** Why: who could not come. Who: side. Basis: WP-19 D19. */
    firstDoctor: DoctorOnList | null;
    /** Why: "it was on Sunday 9:00". Who: side. Basis: WP-19 D18. */
    oldStart: string;
    /** Why: who would come or comes now, with the registration number; null for another time. Who: side. Basis: WP-19 D17. */
    newDoctor: DoctorOnList | null;
    /** Why: the price agreed before. Who: side. Basis: WP-19 D17. */
    oldTaka: number | null;
    /** Why: the price of the new doctor. Who: side. Basis: WP-19 D17. */
    newTaka: number | null;
    /** Why: the question; null when there is none. Who: side. Basis: WP-19 D17. */
    offer: PassOffer | null;
    /** Why: the yes to the new doctor; null when it is given, or this viewer cannot give it. Who: side. Basis: WP-19 D16. */
    consent: NewDoctorConsent | null;
    /** Why: "this time fits me"; null unless the time changed. Who: side. Basis: WP-19 D18. */
    agreeUrl: string | null;
    /** Why: all the money back until the start. Who: side. Basis: WP-19 D18. */
    cancel: CancelOffer | null;
    /** Why: another time is chosen on the page of the booking. Who: side. Basis: D28. */
    bookingUrl: string;
};

/** A call that did not take place, in the words of the server: they say no more than the viewer may know. */
export type CallNotHeld = {
    /** Why: what happened, in one sentence. Who: side; reader. Basis: WP-24 D24. */
    title: string;
    /** Why: the sentence below it; null when the title is all. Who: side. Basis: WP-24 D24. */
    body: string | null;
    /** Why: the emergency page of the person, for whoever still feels unwell; null when the body is null. Who: side. Basis: WP-24 D24, BR-10. */
    emergencyUrl: string | null;
};

/** patient/booking/show. */
export type BookingShowPage = {
    /** Why: the bar "acting for", from the person in the address and never from the picked one (BookingParts::nameInBar()); null for the own person and a reader: pass the null on to the layout. Who: side; reader. Basis: FR-ACC-04. */
    barName: string | null;
    /** Why: the consult. Who: side; reader. Basis: FR-BKG-02. */
    booking: BookingFacts;
    /** Why: "your doctor cannot come": two buttons, or the plain fact for a reader. Asked now, not read from the mark. Who: side; reader. Basis: D31. */
    doctorCannotCome: boolean;
    /** Why: the call did not take place, and nobody is said to have cancelled it. Who: side; reader. Basis: WP-24 D24. */
    callNotHeld: CallNotHeld | null;
    /** Why: "moved from 17 Jan". Oldest first. Who: side; reader. Basis: D28. */
    earlier: EarlierTime[];
    /** Why: back to the list. Who: side; reader. Basis: route table. */
    listUrl: string;
    /** Why: everything a reader must not see. ABSENT for a reader. Who: side. Basis: D2. */
    own?: BookingOwnPart;
};

// ---------------------------------------------------------------- Group D: the doctor

/** One coming patient. The form is not in the list, only whether there is one. */
export type ConsoleBookingRow = {
    /** Why: whom the doctor will see; null where nobody has a name. Who: doctor. Basis: D6. */
    patientName: string | null;
    /** Why: whole years on that day; null when unknown. Who: doctor. Basis: D6. */
    patientAge: number | null;
    /** Why: female, male, other. Who: doctor. Basis: D6. */
    patientSex: string | null;
    /** Why: when. Who: doctor. Basis: route table. */
    startsAt: string;
    /** Why: until when. Who: doctor. Basis: route table. */
    endsAt: string;
    /** Why: video or audio. Who: doctor. Basis: route table. */
    mode: BookingMode;
    /** Why: first or follow-up. Who: doctor. Basis: FR-BKG-13. */
    label: BookingLabel;
    /** Why: its state: only those of D6 are in the list. Who: doctor. Basis: D6. */
    status: BookingStatus;
    /** Why: "has written something". Who: doctor. Basis: D27. */
    hasForm: boolean;
    /** Why: "has a recording". Who: doctor. Basis: D24. */
    hasVoice: boolean;
    /** Why: has not agreed to this doctor yet (came from a colleague, booked beside a health worker, or is called after a dangerous value): no form, no recording, no page. Who: doctor. Basis: WP-19 D16. */
    waitsForYes: boolean;
    /** Why: this yes can be asked for aloud at the start of the call. Who: doctor. Basis: WP-16 D24. */
    asksAloud: boolean;
    /** Why: opens it; null as long as it waits for that yes. Who: doctor. Basis: route table; WP-19 D16. */
    url: string | null;
    /** Why: "I cannot come"; null from the start on, and for a consult without a time. Who: doctor. Basis: WP-19 D12. */
    cannotComeUrl: string | null;
};

/** console/bookings/index: one day of the own bookings, soonest first; the day is ?day= of the page. */
export type ConsoleBookingsPage = {
    /** Why: the day that is shown. Who: doctor. Basis: route table. */
    day: string;
    /** Why: false for a doctor who is suspended or has left: a sentence stands where the days would be, and there are no rows. Who: doctor. Basis: D6. */
    isApproved: boolean;
    /** Why: "call our office", with its number, for a doctor who is not approved; null for everybody else. Who: doctor. Basis: D6. */
    officePhone: string | null;
    /** Why: the patients of that day. Who: doctor. Basis: route table. */
    bookings: BookingListPage<ConsoleBookingRow>;
};

/** Where a line of the AI comes from: a question of the form by its id, or the recording. */
export type VisitAiSource = {
    /** Why: names the source beside the line. Who: doctor. Basis: WP-20 D12. */
    type: 'form_field' | 'voice_note';
    /** Why: which question of the form; null for the recording. Who: doctor. Basis: WP-20 D12. */
    question: string | null;
};

/** One line the AI wrote. HEALTH DATA. */
export type VisitAiLine = {
    /** Why: its heading; there is none for a diagnosis. Who: doctor. Basis: WP-20 D11. */
    section: string;
    /** Why: what it says. HEALTH DATA. Who: doctor. Basis: WP-20 D11. */
    text: string;
    /** Why: how sure the AI is, as a word. Who: doctor. Basis: WP-20 D12. */
    sure: 'high' | 'medium' | 'low';
    /** Why: to look it up; empty: the AI named none. Who: doctor. Basis: WP-20 D12. */
    sources: VisitAiSource[];
};

/** What the AI made of the form and the recording, for the doctor of the booking alone. */
export type VisitAi = {
    /** Why: is it there, on its way, off, or not to be had. Who: doctor. Basis: WP-20 D12. */
    state: 'ready' | 'making' | 'later' | 'off' | 'unavailable' | 'nothing';
    /** Why: the patient has written something else since. Who: doctor. Basis: WP-20 D12. */
    changed: boolean;
    /** Why: "practice text" over lines that are made up. Who: doctor. Basis: WP-20 D5. */
    practice: boolean;
    /** Why: the brief. HEALTH DATA. Who: doctor. Basis: WP-20 D11. */
    lines: VisitAiLine[];
    /** Why: what was said, in three lines at most. HEALTH DATA. Who: doctor. Basis: WP-20 D11. */
    voice: VisitAiLine[];
    /** Why: when it comes; only with "later". Who: doctor. Basis: WP-20 D11. */
    minutesBefore: number | null;
};

/** console/bookings/show: opening it writes the access log. No phone, no price, no refund, no ticked sign. */
export type ConsoleBookingPage = {
    /** Why: who, when, type, state. Who: doctor. Basis: D6. */
    booking: ConsoleBookingRow;
    /** Why: the questions of the form that was filled in; empty without a form. Who: doctor. Basis: D27. */
    questions: IntakeQuestion[];
    /** Why: what the patient wrote. HEALTH DATA. Who: doctor. Basis: D6. */
    answers: IntakeAnswer[];
    /** Why: what the patient said; null without a recording. Who: doctor. Basis: D24. */
    voice: VoiceNote | null;
    /** Why: the brief of the AI; null for a login that may not see it. HEALTH DATA. Who: doctor. Basis: WP-20 D12. */
    ai: VisitAi | null;
    /** Why: who sent this patient and why; null without a referral that the patient agreed to and booked. HEALTH DATA. Who: doctor of the booking. Basis: D43. */
    referral: ReferralReason | null;
    /** Why: "nothing written yet" is said only while the patient can still write. Who: doctor. Basis: D27. */
    patientCanWrite: boolean;
    /** Why: back to the day. Who: doctor. Basis: route table. */
    listUrl: string;
    /** Why: the way into the call; null while it is not paid, when it is over and while calls are switched off. A plain link, as for the patient. Who: doctor. Basis: WP-16 D8. */
    callUrl: string | null;
    /** Why: the page of the recording; null: there is none. Who: doctor. Basis: WP-16 29. */
    recordingUrl: string | null;
    /** Why: the doctor's own words about a consult they gave, once; null before its end and 30 days after it. Who: doctor. Basis: WP-15 D37. */
    note: { isSent: boolean; url: string } | null;
    /** Why: which health worker sits beside the patient; absent when nobody helped. Who: doctor. Basis: WP-24 D24. */
    helpedBy?: string;
};

// ---------------------------------------------------------------- The doctor cannot come (WP-19b)

/** A doctor as a list shows them: without the field, which is the same for all of them. */
export type DoctorOnList = {
    /** Why: who it is; null for an erased doctor. Who: side; doctor; office. Basis: FR-BKG-02. */
    name: string | null;
    /** Why: the title before the name. Who: side; doctor; office. Basis: FR-BKG-02. */
    title: string | null;
    /** Why: the small photo; null when there is none. Who: side; doctor; office. Basis: FR-DOC-07. */
    photoSmallUrl: string | null;
    /** Why: the registration number stands wherever a doctor is shown. Who: side; doctor; office. Basis: FR-DOC-07. */
    bmdcNumber: string | null;
};

/** One doctor who is free at the same time. */
export type PassDoctor = {
    /** Why: the order names the time of that doctor. Who: doctor; office. Basis: WP-19 D16. */
    slotId: string;
    /** Why: who. Who: doctor; office. Basis: WP-19 D16. */
    doctor: DoctorOnList | null;
    /** Why: the price of today; goes back as shown. Who: doctor; office. Basis: WP-19 D16. */
    feeTaka: number;
    /** Why: above 0 the patient is asked first. Who: doctor; office. Basis: WP-19 D16. */
    differenceTaka: number;
};

/** The doctors to choose from. */
export type PassChoice = {
    /** Why: false as long as nobody works out a fee difference. Who: doctor; office. Basis: WP-13 D32. */
    isOpen: boolean;
    /** Why: at most twenty at once, by name. Who: doctor; office. Basis: WP-19 D16. */
    doctors: PassDoctor[];
    /** Why: the next ones; null when these are all. Who: doctor; office. Basis: WP-19 D16. */
    nextUrl: string | null;
};

/** Another free time of the same doctor. */
export type OwnTimes = {
    /** Why: the day that is shown. Who: doctor; office. Basis: WP-19 D18. */
    day: string;
    /** Why: the days of the picker. Who: doctor; office. Basis: WP-19 D18. */
    days: FreeDay[];
    /** Why: the free times of that day, of the same type. Who: doctor; office. Basis: WP-19 D18. */
    times: FreeTime[];
};

/** A dearer doctor was offered, and the patient has not answered yet. */
export type WaitsForPatient = {
    /** Why: whom they were offered. Who: doctor; office. Basis: WP-19 D16. */
    doctor: DoctorOnList | null;
    /** Why: what it costs more. Who: doctor; office. Basis: WP-19 D16. */
    differenceTaka: number;
    /** Why: "waits for the patient until 14:10". Who: doctor; office. Basis: DC-21. */
    until: string;
};

/** The consult in question. No form, no recording, no phone. */
export type CannotComeBooking = {
    /** Why: when. Who: doctor; office. Basis: WP-19 D12. */
    startsAt: string | null;
    /** Why: until when. Who: doctor; office. Basis: WP-19 D12. */
    endsAt: string | null;
    /** Why: video or audio. Who: doctor; office. Basis: WP-19 D16. */
    mode: BookingMode;
    /** Why: what the office says on the phone; null for a doctor. Who: office. Basis: D46. */
    number: string | null;
    /** Why: the doctor's own patient; null for anybody else, also for a supervisor. Who: the doctor of the booking. Basis: D6. */
    patientName: string | null;
};

/**
 * console/bookings/cannot-come and admin/bookings/cannot-come (DC-21). POST `actUrl` with { action, slot_id (pass, reschedule), fee_taka
 * (pass, as shown), reason (5 to 500 characters), once_key, version }. Refusals: errors.reason, errors.slot (`slot_taken`), errors.form.
 */
export type CannotComePage = {
    /** Why: which consult. Who: doctor; office. Basis: WP-19 D12. */
    booking: CannotComeBooking;
    /** Why: whose consult it is; null for the doctor of it. Who: a supervisor; office. Basis: WP-19 D14. */
    doctor: DoctorOnList | null;
    /** Why: goes back with the order. Who: doctor; office. Basis: spec/05 1.7. */
    version: string | null;
    /** Why: a second tap does nothing twice. Who: doctor; office. Basis: WP-19 D12. */
    onceKey: string;
    /** Why: does it; null when `closed` says why not. Who: doctor; office. Basis: WP-19 D14. */
    actUrl: string | null;
    /** Why: back to where they came from. Who: doctor; office. Basis: route table. */
    backUrl: string;
    /** Why: the sentence in place of the choices. Who: doctor; office. Basis: WP-19 D12. */
    closed: CannotComeClosed | null;
    /** Why: the offer that waits; a new order ends it. Who: doctor; office. Basis: WP-19 D16. */
    offer: WaitsForPatient | null;
    /** Why: another doctor at the same time; null when closed. Who: doctor; office. Basis: WP-19 D16. */
    pass: PassChoice | null;
    /** Why: another time of the same doctor; null when closed. Who: doctor; office. Basis: WP-19 D18. */
    times: OwnTimes | null;
};

// ---------------------------------------------------------------- Group D: the office

/** One booking of the office list. No form, no recording, no ticked sign, no speciality. */
export type OfficeBookingRow = {
    /** Why: what the patient says on the phone. Who: office. Basis: D46. */
    number: string;
    /** Why: whose consult it is; null without a name, never a masked phone. Who: office. Basis: D46. */
    patientName: string | null;
    /**
     * Why: the number to call. In full only on a row whose doctor cannot come or could not (the call list of D31); masked on every
     * other row, and in full again on the page of the booking. Whoever is shown a number in full writes the access log of its person,
     * one insert for a page of rows. Null without a phone. Who: office. Basis: D46.
     */
    phone: string | null;
    /** Why: whose number it is: a child or a parent without a login has none, so it is of who can decide. Only with a number in full. Who: office. Basis: D46. */
    phoneOf: PhoneOf | null;
    /** Why: whom to ask for. Only with a number in full: a masked row names no relative. Null without a name, never a masked phone. Who: office. Basis: D46. */
    phoneName: string | null;
    /** Why: who booked: the patient, or who helped. Who: office. Basis: D46. */
    bookedBy: ActedBy;
    /** Why: with whom. Who: office. Basis: D46. */
    doctorName: string | null;
    /** Why: when. Who: office. Basis: D46. */
    startsAt: string | null;
    /** Why: video or audio. Who: office. Basis: D46. */
    mode: BookingMode;
    /** Why: its state. Who: office. Basis: D46. */
    status: BookingStatus;
    /** Why: its price. Who: office. Basis: D46. */
    feeTaka: number;
    /** Why: the call list: asked now by its cause. Who: office. Basis: D31. */
    doctorCannotCome: boolean;
    /** Why: the doctor can come after all, and this patient was called already. Who: office. Basis: D31. */
    standsAgain: boolean;
    /** Why: the time no longer fits the plan of the doctor, and the consult stands. Who: office. Basis: D31. */
    planChanged: boolean;
    /** Why: the login of the doctor is locked, from 24 hours before. Who: office. Basis: D31. */
    doctorLocked: boolean;
    /** Why: "called at 10:15"; null when nobody has called. Who: office. Basis: D31. */
    calledAt: string | null;
    /** Why: who of the staff called; null when nobody has or they have no name, never a masked phone. Who: office. Basis: D31. */
    calledByName: string | null;
    /** Why: POST without a body: "called". Null unless a call is due and the viewer may. Who: office with `booking.bookings.change`. Basis: D31. */
    calledUrl: string | null;
    /** Why: opens it. Who: office. Basis: route table. */
    url: string;
};

/**
 * admin/bookings/index. Filters in the address: filter[day], filter[status], filter[kind], filter[doctor_out]=1. A NUMBER or a PHONE
 * to search for never stands in the address: it travels in the header X-Dorodi-Search and must match exactly. A search writes one
 * access-log row for each person it found, whether or not a number is shown in full: nobody looks somebody up without a trace.
 */
export type OfficeBookingsPage = {
    /** Why: the bookings of the day, or the call list, soonest first. Who: office. Basis: Q9, D31. */
    bookings: BookingListPage<OfficeBookingRow>;
};

/** One step in the life of a booking. */
export type BookingStatusStep = {
    /** Why: the state it got. Who: office. Basis: D46. */
    to: BookingStatus;
    /** Why: when. Who: office. Basis: D46. */
    at: string;
    /** Why: who: the name of a member of staff, else null (the patient's side or the system). Who: office. Basis: D46. */
    byStaffName: string | null;
};

/**
 * POST `url` with { gives: 'rule' | 'all', share_bp (as shown for `rule`), reason (10 to 500 characters), version }; goes back
 * (303). Refusals: errors.reason, errors.form (`share_changed`, `not_open_any_more`, `stale_write`).
 */
export type OfficeCancel = {
    /** Why: cancels. Who: office with `booking.bookings.change`. Basis: D29. */
    url: string;
    /** Why: what the rule gives back, sent back as shown; null for an unpaid booking. Who: office. Basis: D29. */
    ruleBp: number | null;
    /** Why: the same in taka. Who: office. Basis: D29. */
    ruleTaka: number | null;
};

/** What was done when the doctor could not come. */
export type DoctorOutLine = {
    /** Why: cancelled, another doctor, or another time. Who: office. Basis: WP-19 D12. */
    action: DoctorOutAction;
    /** Why: what the patient said to a dearer doctor. Who: office. Basis: WP-19 D17. */
    decision: PatientDecision;
    /** Why: when. Who: office. Basis: WP-19 D19. */
    at: string;
    /** Why: who of the staff did it for the doctor; null when the doctor did. Who: office. Basis: WP-19 D14. */
    byStaffName: string | null;
    /** Why: the words of the reason; null for whoever may not act for a doctor. No patient ever reads them. Who: office with `booking.doctor_emergency.act`. Basis: WP-19 D19. */
    reason: string | null;
};

/** admin/bookings/show: opening it writes the access log. */
export type OfficeBookingPage = {
    /** Why: the row, with the phone in full. Who: office. Basis: D46. */
    booking: OfficeBookingRow;
    /** Why: goes back with a cancel. Who: office. Basis: spec/05 1.7. */
    version: string;
    /** Why: its life so far, oldest first. Who: office. Basis: D46. */
    steps: BookingStatusStep[];
    /** Why: earlier times. Who: office. Basis: D28. */
    earlier: EarlierTime[];
    /** Why: what is owed back. Who: office. Basis: D29. */
    refund: RefundLine | null;
    /** Why: why the office cancelled it; the words of a member of staff. No health word belongs in it, and the field where it is typed says so. Who: office. Basis: D29. */
    cancelReason: string | null;
    /** Why: what the doctor's side did last; null when nothing. Who: office. Basis: WP-19 D19. */
    doctorOut: DoctorOutLine | null;
    /** Why: acts for a doctor on the phone; null without the right, from the start on, and for the own side. Who: office with `booking.doctor_emergency.act`. Basis: WP-19 D14. */
    cannotComeUrl: string | null;
    /** Why: cancel; null when it is over or the viewer may not. Who: office with `booking.bookings.change`. Basis: D29. */
    cancel: OfficeCancel | null;
    /** Why: who did not come, and where that is put right; null for every other booking. Who: office. Basis: D42. */
    noShow: NoShowBlock | null;
    /** Why: where "the patient wants money back" is written down; null without the right, without money that could go back, with an open request, and for the own side. Who: office with `payments.refunds.request`. Basis: WP-13 D26. */
    askRefundUrl: string | null;
    /** Why: back to the list. Who: office. Basis: route table. */
    listUrl: string;
};

// ---------------------------------------------------------------- The API (/api/v1), snake_case
//
// The same facts, permissions and limits as the pages. openapi/openapi.yaml holds the shapes the apps are generated from; the
// names here are the names there, without `Api`. Errors: problem+json with `code` = the word of booking_errors; a 422 names the
// field in `errors`; `slot_taken` brings `free_slots: ApiFreeSlot[]`, `price_changed` brings `fee_taka`, `too_many_unpaid`
// brings `reason` ('unpaid' | 'lapsed') and `limit`, with 'lapsed' also `again_at`, `danger_list_changed` brings the new `danger_list`, and the 429 of
// POST /danger-checks and the `danger_check_due` of POST /bookings bring `help` (D11).
//
// GET /bookings/{id} has two shapes: ApiBooking for the side and a reader, ApiDoctorBooking for the doctor of the booking. The list
// holds ApiBooking alone: the doctor's list is the console.
//
// The version: GET /bookings/{id} (for the side only: a reader and a doctor never write), POST /bookings, reschedule, cancel and pay answer with the header ETag, GET and PUT intake with
// that of the form. It goes back as If-Match: without it 428, with an old one 412. A row of the list has none: the app opens the
// booking before it changes it. Fields may be added to an answer later (moves left, until when, the rules); an app ignores what it
// does not know.
//
//   GET  /doctors/{id}/slots?from=&to=&mode=     { data: ApiFreeSlot[] }                 guest; at most 31 days
//   GET  /emergency-help?upazila=                { data: ApiEmergencyHelp }              guest
//   GET  /emergency-help/areas                   { data: ApiAreaDistrict[] }             guest: names only
//   POST /danger-checks { version, signs[], person_id?, upazila? }  { data: ApiDangerAnswer }  guest: nothing is stored
//   POST /bookings { slot_id, mode, fee_shown_taka, danger_check_id?, person_id? }  201 { data: ApiHeldBooking }      built
//   GET  /bookings?filter[person_id]=&filter[tab]=&cursor=   { data: ApiBooking[], meta, links }
//   GET  /bookings/{id}                          { data: ApiBooking | ApiDoctorBooking }  side, reader; doctor
//   POST /bookings/{id}/reschedule { slot_id }   { data: ApiHeldBooking }                If-Match: version
//   POST /bookings/{id}/cancel { share_bp, refund_to? }  { data: ApiHeldBooking }        If-Match: version
//   GET  /bookings/{id}/intake                   { data: ApiIntake }                     side, doctor
//   PUT  /bookings/{id}/intake { answers }       { data: ApiIntake }                     If-Match: version, `W/"0"` before the first save
//   POST /bookings/{id}/voice-notes (file recording)  201 { data: ApiVoiceNote }
//   GET  /bookings/{id}/voice-notes/{note}       { data: ApiVoiceNote }                  side, doctor
//   GET  /bookings/{id}/voice-notes/{note}/sound the sound itself, with the token       side, doctor
//   POST /bookings/{id}/consent { consent, version, shown_locale }  201 { data: { consent_record_id } }                built
//   GET and POST /bookings/{id}/pay: module Payments (types/payment-pages.d.ts, openapi.yaml)

/** One free time (schema FreeSlot). */
export type ApiFreeSlot = {
    /** Why: the booking names it. Who: everybody. Basis: D12. */
    id: string;
    /** Why: the time. Who: everybody. Basis: D12. */
    starts_at: string;
    /** Why: its end. Who: everybody. Basis: D12. */
    ends_at: string;
    /** Why: video, audio or both. Who: everybody. Basis: D12. */
    modes: BookingMode[];
};

/** Schema HeldBooking (Http\Resources\HeldBooking): the answer to every write that changes the state of a booking. */
export type ApiHeldBooking = {
    /** Why: names it. Who: side. Basis: spec/05 M04. */
    id: string;
    /** Why: what the patient says on the phone. Who: side. Basis: spec/02. */
    number: string;
    /** Why: for whom. Who: side. Basis: spec/05 M04. */
    person_id: string;
    /** Why: its state. Who: side. Basis: D21. */
    status: BookingStatus;
    /** Why: when. Who: side. Basis: D21. */
    scheduled_start: string | null;
    /** Why: the clock; null unless it waits for a payment. Who: side. Basis: D16. */
    pay_by: string | null;
    /** Why: the price agreed. Who: side. Basis: D18. */
    fee_taka: number;
    /** Why: the consult of the consent. Who: side. Basis: RT-31. */
    consult_id: string | null;
};

/** The doctor of a booking in the app. */
export type ApiBookedDoctor = {
    /** Why: opens the page of the doctor. Who: side; reader. Basis: FR-BKG-02. */
    id: string;
    /** Why: who. Who: side; reader. Basis: FR-BKG-02. */
    name: string | null;
    /** Why: the title before the name. Who: side; reader. Basis: FR-BKG-02. */
    title: string | null;
    /** Why: the registration number stands wherever a doctor is shown. Who: side; reader. Basis: FR-DOC-07. */
    bmdc_number: string | null;
};

/** Schema Booking. For a reader the three keys that are the side's alone are ABSENT. */
export type ApiBooking = {
    /** Why: names it. Who: side; reader. Basis: spec/05 M04. */
    id: string;
    /** Why: the number. Who: side; reader. Basis: spec/02. */
    number: string;
    /** Why: whose it is. Who: side; reader. Basis: spec/05 M04. */
    person_id: string;
    /** Why: with whom. Who: side; reader. Basis: FR-BKG-02. */
    doctor: ApiBookedDoctor | null;
    /** Why: when. Who: side; reader. Basis: FR-BKG-02. */
    scheduled_start: string | null;
    /** Why: until when. Who: side; reader. Basis: FR-BKG-02. */
    scheduled_end: string | null;
    /** Why: video or audio. Who: side; reader. Basis: FR-BKG-02. */
    mode: BookingMode;
    /** Why: first or follow-up. Who: side; reader. Basis: FR-BKG-13. */
    label: BookingLabel;
    /** Why: its state. Who: side; reader. Basis: D21. */
    status: BookingStatus;
    /** Why: two buttons, or the plain fact for a reader. Who: side; reader. Basis: D31. */
    doctor_cannot_come: boolean;
    /** Why: the price agreed. Who: side; reader. Basis: D18. */
    fee_taka: number;
    /** Why: the clock; null unless it waits for a payment. Who: side. ABSENT for a reader. Basis: D16. */
    pay_by?: string | null;
    /** Why: what a cancel gives back now, sent back with it. Who: side. ABSENT for a reader. Basis: D29. */
    cancel_share_bp?: number | null;
    /** Why: that share in taka, an open amount of the booking taken off. Who: side. ABSENT for a reader. Basis: D29; WP-13 D27. */
    cancel_taka?: number | null;
    /** Why: what comes back in taka; null when nothing was decided, and while `refund_state` is `not_yet` or `second_person`. Who: side. ABSENT for a reader. Basis: D29. */
    refund_taka?: number | null;
    /** Why: where that money is; null when nothing was decided. Who: side. ABSENT for a reader. Basis: WP-13 D20 to 23. */
    refund_state?: RefundState | null;
};

/** Schema DoctorBooking: what the doctor of the booking gets. No money, no number, no id of the person. */
export type ApiDoctorBooking = {
    /** Why: names it. Who: doctor. Basis: spec/05 M04. */
    id: string;
    /** Why: when. Who: doctor. Basis: FR-BKG-02. */
    scheduled_start: string | null;
    /** Why: until when. Who: doctor. Basis: FR-BKG-02. */
    scheduled_end: string | null;
    /** Why: video or audio. Who: doctor. Basis: FR-BKG-02. */
    mode: BookingMode;
    /** Why: first or follow-up. Who: doctor. Basis: FR-BKG-13. */
    label: BookingLabel;
    /** Why: its state. Who: doctor. Basis: D6. */
    status: BookingStatus;
};

/** Who to call (schema EmergencyHelpline). */
export type ApiHelpline = {
    /** Why: the name. Who: everybody. Basis: FR-NTF-07. */
    name_bn: string;
    /** Why: the name. Who: everybody. Basis: FR-NTF-07. */
    name_en: string;
    /** Why: the number to call. Who: everybody. Basis: FR-NTF-07. */
    number: string;
    /** Why: when somebody answers. Who: everybody. Basis: FR-NTF-07. */
    available: string | null;
};

/** Where to go (schema EmergencyHospital). */
export type ApiHospital = {
    /** Why: the name. Who: everybody. Basis: FR-NTF-08. */
    name_bn: string;
    /** Why: the name. Who: everybody. Basis: FR-NTF-08. */
    name_en: string;
    /** Why: what kind. Who: everybody. Basis: FR-NTF-08. */
    kind: string;
    /** Why: call before going. Who: everybody. Basis: FR-NTF-08. */
    phone: string | null;
    /** Why: how to find it. Who: everybody. Basis: FR-NTF-08. */
    address: string | null;
    /** Why: those with an emergency room first. Who: everybody. Basis: FR-NTF-08. */
    has_emergency: boolean;
    /** Why: maps. Who: everybody. Basis: FR-NTF-08. */
    lat: string | null;
    /** Why: maps. Who: everybody. Basis: FR-NTF-08. */
    lng: string | null;
};

/** One upazila (schema EmergencyArea). */
export type ApiArea = {
    /** Why: goes into ?upazila=. Who: everybody. Basis: D9. */
    id: string;
    /** Why: its name. Who: everybody. Basis: FR-NTF-08. */
    name_bn: string;
    /** Why: its name. Who: everybody. Basis: FR-NTF-08. */
    name_en: string;
};

/** One district with every upazila of it, covered or not (schema EmergencyAreaDistrict). */
export type ApiAreaDistrict = {
    /** Why: names it. Who: everybody. Basis: D9. */
    id: string;
    /** Why: its name. Who: everybody. Basis: FR-NTF-08. */
    name_bn: string;
    /** Why: its name. Who: everybody. Basis: FR-NTF-08. */
    name_en: string;
    /** Why: the second step of the picker. Who: everybody. Basis: FR-NTF-08. */
    upazilas: ApiArea[];
};

/** Schema EmergencyHelp. */
export type ApiEmergencyHelp = {
    /** Why: 999. Who: everybody. Basis: BR-10. */
    number: string;
    /** Why: who to call. Who: everybody. Basis: D9. */
    helplines: ApiHelpline[];
    /** Why: where to go. Who: everybody. Basis: D9. */
    hospitals: ApiHospital[];
};

/** Schema DangerAnswer. */
export type ApiDangerAnswer = {
    /** Why: go on or stop. Who: the one who asked. Basis: D7. */
    result: DangerResult;
    /** Why: goes with the booking; null for a guest and after a tick. Who: side. Basis: D7, D8. */
    check_id: string | null;
    /** Why: until when it counts; null like `check_id`. Who: side. Basis: D8. */
    valid_until: string | null;
    /** Why: help first after a tick; null when clear. Who: the one who asked. Basis: BR-10. */
    help: ApiEmergencyHelp | null;
};

export type DangerResult = 'clear' | 'emergency';

/** One answer of the form in the app. */
export type ApiIntakeAnswer = {
    /** Why: which question. Who: side; doctor. Basis: D27. */
    question: string;
    /** Why: HEALTH DATA. Who: side; doctor. Basis: D6, D27. */
    answer: string;
};

/** One choice of a question in the app. */
export type ApiIntakeOption = {
    /** Why: the answer names it. Who: side; doctor. Basis: D27. */
    id: string;
    /** Why: the choice. Who: side; doctor. Basis: D27. */
    label_bn: string;
    /** Why: the choice. Who: side; doctor. Basis: D27. */
    label_en: string;
};

/** One question in the app. */
export type ApiIntakeQuestion = {
    /** Why: the answer names it. Who: side; doctor. Basis: D27. */
    id: string;
    /** Why: which field to draw. Who: side; doctor. Basis: D27. */
    type: QuestionType;
    /** Why: the question. Who: side; doctor. Basis: D27. */
    label_bn: string;
    /** Why: the question. Who: side; doctor. Basis: D27. */
    label_en: string;
    /** Why: must be answered. Who: side; doctor. Basis: D27. */
    required: boolean;
    /** Why: the choices. Who: side; doctor. Basis: D27. */
    options: ApiIntakeOption[];
};

/** Schema Intake. The version is the ETag of the answer. */
export type ApiIntake = {
    /** Why: the questions. Who: side; doctor. Basis: D27. */
    questions: ApiIntakeQuestion[];
    /** Why: the answers. Who: side; doctor. Basis: D27. */
    answers: ApiIntakeAnswer[];
    /** Why: may it still be changed. Who: side; doctor (always false). Basis: D27. */
    editable: boolean;
    /** Why: the recording; null without one. Who: side; doctor. Basis: D24. */
    voice_note: ApiVoiceNote | null;
};

/** Schema VoiceNote. */
export type ApiVoiceNote = {
    /** Why: names it. Who: side; doctor. Basis: D24. */
    id: string;
    /** Why: plays it: the address of the sound in the API, asked with the same token. Who: side; doctor. Basis: D24. */
    url: string;
    /** Why: how long. Who: side; doctor. Basis: D24. */
    seconds: number;
    /** Why: when. Who: side; doctor. Basis: D24. */
    recorded_at: string;
};

// ---------------------------------------------------------------- 12c: a doctor sends the patient to another doctor

export type ReferralKind = 'referral' | 'second_opinion';

/** A referral to any doctor of a field, on the list of the doctors. */
export type FieldReferral = ReferralNote & { speciality: string };

/** Where it stands now. `booked` also while the booking waits for its payment. */
export type ReferralState =
    | 'waiting'
    | 'agreed'
    | 'booked'
    | 'declined'
    | 'expired';

export type ReferralNote = {
    /** Why: another doctor or a second opinion. Who: the person and a manager of the family. Basis: D43. */
    kind: ReferralKind;
    /** Why: who asked for it; null when that account was erased. Who: the person and a manager of the family. Basis: D43. */
    from: string | null;
};

export type ReferralCount = {
    /** Why: "a doctor waits for your answer". Who: the person and a manager of the family. Basis: D43. */
    waiting: number;
    /** Why: the list. Who: the person and a manager of the family. Basis: D43. */
    url: string;
};

/** HEALTH DATA. For the doctor of the booking that came of it. */
export type ReferralReason = {
    /** Why: another doctor or a second opinion. Who: doctor of the booking. Basis: D43. */
    kind: ReferralKind;
    /** Why: who asked; null when that account was erased. Who: doctor of the booking. Basis: D43. */
    from: string | null;
    /** Why: why the patient comes. Who: doctor of the booking. Basis: D43, FL-42. */
    reason: string;
    /** Why: how old the question is. Who: doctor of the booking. Basis: D43. */
    askedAt: string;
};

export type ReferralFacts = {
    /** Why: another doctor or a second opinion. Who: the person and a manager of the family. Basis: D43. */
    kind: ReferralKind;
    /** Why: who asks; null when that account was erased. Who: the person and a manager of the family. Basis: D43. */
    from: string | null;
    /** Why: whom to see; null for any doctor of a speciality, or when that account was erased. Who: the person and a manager of the family. Basis: D43. */
    toDoctor: string | null;
    /** Why: the field, when no doctor is named. Who: the person and a manager of the family. Basis: D43. */
    toSpeciality: string | null;
    /** Why: when it was asked. Who: the person and a manager of the family. Basis: D43. */
    askedAt: string;
    /** Why: until when it can be answered and booked. Who: the person and a manager of the family. Basis: D43. */
    until: string;
    /** Why: where it stands. Who: the person and a manager of the family. Basis: D43. */
    state: ReferralState;
};

export type ReferralRow = {
    /** Why: one line of the list, without the reason. Who: the person and a manager of the family. Basis: D43. */
    referral: ReferralFacts;
    /** Why: opens it. Who: the person and a manager of the family. Basis: D43. */
    url: string;
};

/** patient/referrals/index: GET P/referrals. */
export type ReferralListPage = {
    /** Why: the bar "acting for"; null for the own person. Who: the person and a manager of the family. Basis: D43. */
    barName: string | null;
    /** Why: the referrals, newest first. Who: the person and a manager of the family. Basis: D43. */
    referrals: BookingListPage<ReferralRow>;
    /** Why: back to the consults. Who: the person and a manager of the family. Basis: D43. */
    bookingsUrl: string;
};

/** patient/referrals/show: GET P/referrals/{referral}. HEALTH DATA (the reason). */
export type ReferralPage = {
    /** Why: the bar "acting for"; null for the own person. Who: the person and a manager of the family. Basis: D43. */
    barName: string | null;
    /** Why: who, whom, until when. Who: the person and a manager of the family. Basis: D43. */
    referral: ReferralFacts;
    /** Why: what the doctor wrote, before anybody says yes. Who: the person and a manager of the family. Basis: D43. */
    reason: string;
    /** Why: the text the yes is to; null once it is answered. Who: the person and a manager of the family. Basis: D43. */
    text: ConsentText | null;
    /** Why: POST with { consent: true, version, shown_locale }; null when it cannot be answered. Refusals: errors.version (`consent_text_changed`), errors.form (`referral_closed`). Who: the person and a manager of the family. Basis: D43. */
    acceptUrl: string | null;
    /** Why: POST without a body, also after a yes while nothing is booked; else null. Who: the person and a manager of the family. Basis: D43. */
    declineUrl: string | null;
    /** Why: after the yes: the doctor, or the doctors; null while it cannot be booked. Who: the person and a manager of the family. Basis: D43. */
    bookUrl: string | null;
    /** Why: says that this doctor or field cannot be booked now. Who: the person and a manager of the family. Basis: D43. */
    toGone: boolean;
    /** Why: the consult that was booked for it. Who: the person and a manager of the family. Basis: D43. */
    bookingUrl: string | null;
    /** Why: back to the list. Who: the person and a manager of the family. Basis: D43. */
    listUrl: string;
};

// ---------------------------------------------------------------- Component names

export type BookingPageComponents = {
    'patient/booking/start': BookingStartPage;
    'patient/booking/emergency': BookingEmergencyPage;
    'patient/booking/doctors': BookingDoctorsPage;
    'patient/booking/times': BookingTimesPage;
    'patient/booking/steps': BookingStepsPage;
    'patient/booking/list': BookingListViewPage;
    'patient/booking/show': BookingShowPage;
    'patient/booking/new-doctor': NewDoctorPage;
    'patient/referrals/index': ReferralListPage;
    'patient/referrals/show': ReferralPage;
    'console/bookings/index': ConsoleBookingsPage;
    'console/bookings/show': ConsoleBookingPage;
    'console/bookings/cannot-come': CannotComePage;
    'admin/bookings/index': OfficeBookingsPage;
    'admin/bookings/show': OfficeBookingPage;
    'admin/bookings/cannot-come': CannotComePage;
};
