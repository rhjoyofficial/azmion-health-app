// The props contract of the pages of WP-12b, "a doctor now" (plan-WP-12 decisions 34 to 42). The rules at the top of booking-pages.d.ts
// hold here too: every field says Why, Who and the Basis; every address arrives as a prop, or null and there is no button; money is whole
// taka; a moment is ISO 8601 in UTC; refusals come back in `errors` with words from `booking_errors`.
//
//   duty       = the duty doctor, about the own offer and the own patient only;
//   supervisor = a supervisor of a shift of "a doctor now" that runs at this moment.
//
// Before the yes a doctor learns no name, no age and no sign of the patient. No page asks more often than every ten seconds; the live
// line (kit/queue/live.tsx) only says "ask now".
import type {
    BookingLabel,
    BookingMode,
    CancelOffer,
    Coverage,
    HelpNow,
    IntakeAnswer,
    IntakeQuestion,
    VoiceNote,
} from './booking-pages';

/** App\Modules\Booking\Support\InstantState; only `open` can be bought. */
export type InstantWord = 'open' | 'busy' | 'no_doctor' | 'closed';

/** The state of a patient in the line. `ended`: the page of the booking says how. */
export type WaitWord = 'waiting' | 'assigned' | 'ended';

/** One way to talk, with its price. */
export type InstantMode = {
    /** Why: the choice. Who: side. Basis: D37. */
    mode: BookingMode;
    /** Why: the price of the speciality, sent back as it was shown. Who: side. Basis: D16, D37. */
    feeTaka: number;
};

/** GET `app.people.instant`. */
export type InstantStartPage = {
    /** Why: the bar "acting for"; null for the own person. Who: side. Basis: FR-ACC-04. */
    barName: string | null;
    /** Why: is a doctor there, and can it be bought. Who: side. Basis: D34. */
    state: InstantWord;
    /** Why: "about 16 minutes"; with `open` and `busy`. Who: side. Basis: D35. */
    waitMinutes: number | null;
    /** Why: the start of the next published shift; with `closed`, when there is one. Who: side. Basis: D34. */
    opensAt: string | null;
    /** Why: "booking opens soon". Who: side. Basis: D23. */
    bookingOpen: boolean;
    /** Why: "we do not serve this area yet". Who: side. Basis: D13. */
    coverage: Coverage;
    /** Why: the words of `coverage.outside_text`; null while the area is covered. Who: side. Basis: D13. */
    outsideText: string | null;
    /** Why: puts the area right; null for a viewer who may not. Who: side. Basis: FR-ACC-02. */
    profileUrl: string | null;
    /** Why: the sign-up text must be accepted first; null when it is current. Who: side. Basis: FR-ACC-06. */
    consentUrl: string | null;
    /** Why: new terms wait and this viewer may not agree to them. Who: side. Basis: FR-ACC-06. */
    consentWaits: string | null;
    /** Why: the ways to talk that have a price; empty: nothing can be bought. Who: side. Basis: D37. */
    modes: InstantMode[];
    /** Why: the danger questions come first; null when they are answered. Who: side. Basis: BR-10, D40. */
    dangerUrl: string | null;
    /** Why: names the check that counts, sent with the order. Only a check of THIS login. Who: side. Basis: D8. */
    dangerCheckId: string | null;
    /** Why: this login ticked a sign a moment ago and still wants to talk: goes to the front. Who: the login that ticked. Basis: D40. */
    isUrgent: boolean;
    /** Why: POST { mode, fee_shown_taka, danger_check_id, urgent }; null when it cannot be bought now. Who: side. Basis: D34. */
    joinUrl: string | null;
    /** Why: this person stands in the line already: go on there. Who: side. Basis: D34. */
    runningUrl: string | null;
    /** Why: the other way: a time with a doctor. Who: side. Basis: D34. */
    bookUrl: string;
    /** Why: the emergency page, always one tap away. Who: side. Basis: BR-10. */
    emergencyUrl: string;
    /** Why: 999 and the helplines, whatever fails. Who: side. Basis: D9, D40. */
    help: HelpNow;
};

/** The doctor who said yes, as the law wants it shown before the call. */
export type QueueDoctor = {
    /** Why: who it is. Who: side. Basis: FR-BKG-03. */
    name: string;
    /** Why: the degrees. Who: side. Basis: D39. */
    degrees: string | null;
    /** Why: the BMDC number. Who: side. Basis: FR-BKG-03. */
    bmdcNumber: string;
    /** Why: the picture; null without one. Who: side. Basis: D39. */
    photoUrl: string | null;
};

/** GET `app.people.bookings.queue`, asked again every ten seconds and at each word of the live line. */
export type InstantWaitPage = {
    /** Why: the bar "acting for"; null for the own person. Who: side. Basis: FR-ACC-04. */
    barName: string | null;
    /** Why: the clock of the server, for `waitUntil`. Who: side. Basis: D16. */
    serverNow: string;
    /** Why: names the live line. Who: side. Basis: D44. */
    bookingId: string;
    /** Why: what stands on the page. Who: side. Basis: D38. */
    state: WaitWord;
    /** Why: "2 people before you"; null once a doctor said yes. Who: side. Basis: FR-BKG-04. */
    ahead: number | null;
    /** Why: "about 16 minutes"; null without a doctor there. Who: side. Basis: D35. */
    waitMinutes: number | null;
    /** Why: "if nobody comes until 10:20 your money goes back"; null once a doctor said yes. Who: side. Basis: D38. */
    waitUntil: string | null;
    /** Why: the doctor, at once after the yes. Who: side. Basis: D39. */
    doctor: QueueDoctor | null;
    /** Why: the room of the call; null until WP-16 gives one. Who: side. Basis: WP-16. */
    callUrl: string | null;
    /** Why: why this login may not join the call that there is, and who can; null otherwise. Who: side. Basis: FR-ACC-06. */
    callClosed: string | null;
    /** Why: what was paid, beside what comes back. Who: side. Basis: D29. */
    feeTaka: number;
    /** Why: what leaving gives back now; DELETE its `url` with { share_bp, refund_to? }. Null when it cannot be left any more. Who: side. Basis: D29. */
    leave: CancelOffer | null;
    /** Why: the page of the booking: the form, the receipt, how it ended. Who: side. Basis: D27. */
    bookingUrl: string;
    /** Why: the emergency page stays on the waiting page. Who: side. Basis: D40. */
    emergencyUrl: string;
    /** Why: 999 and the helplines. Who: side. Basis: D40. */
    help: HelpNow;
};

// ---------------------------------------------------------------- Group G, the duty desk

/** The switch of the duty doctor (App\Modules\Doctors\Enums\DutyAvailability). */
export type DutySwitch = 'off' | 'available' | 'busy' | 'away';

/** The one open offer of this doctor. No name, no age, no sign: that comes with the yes. */
export type DutyOffer = {
    /** Why: names the entry on the live line. Who: duty. Basis: D44. */
    entryId: string;
    /** Why: video or audio. Who: duty. Basis: spec/05 l.398. */
    mode: BookingMode;
    /** Why: how long the patient has waited. Who: duty. Basis: spec/05 l.398. */
    enteredAt: string;
    /** Why: the clock of 30 seconds. Who: duty. Basis: D38. */
    expiresAt: string;
    /** Why: POST, no body; errors.form `offer_expired`. Who: duty. Basis: D39. */
    acceptUrl: string;
    /** Why: POST, no body. Who: duty. Basis: D38. */
    declineUrl: string;
};

/** The patient this doctor said yes to. */
export type DutyPatient = {
    /** Why: names the entry on the live line. Who: duty. Basis: D44. */
    entryId: string;
    /** Why: whom to greet; null when nobody gave a name. Who: duty. Basis: D39. */
    name: string | null;
    /** Why: video or audio. Who: duty. Basis: D39. */
    mode: BookingMode;
    /** Why: first or follow-up. Who: duty. Basis: FR-BKG-13. */
    label: BookingLabel;
    /** Why: when the yes was said: the minutes until a person looks at it run from here. Who: duty. Basis: D41. */
    assignedAt: string;
    /** Why: the danger signs that were ticked, in the language of the page; empty without one. HEALTH DATA. Who: duty, after the yes. Basis: D40. */
    signs: string[];
    /** Why: the form and the voice note, on the page WP-12a has. Who: duty. Basis: D6. */
    bookingUrl: string;
    /** Why: the room of the call; null until WP-16 gives one. Who: duty. Basis: WP-16. */
    callUrl: string | null;
    /** Why: "practice: end", on a practice machine only, else null. Who: duty. Basis: D39. */
    finishUrl: string | null;
};

/** GET `console.duty.index`, asked again every ten seconds. */
export type DutyDeskPage = {
    /** Why: the clock of the server, for the 30 seconds. Who: duty. Basis: D38. */
    serverNow: string;
    /** Why: names the live line. Who: duty. Basis: D44. */
    doctorId: string;
    /** Why: the end of the own shift that runs; null: no shift, and nothing below. Who: duty. Basis: route table. */
    shiftEndsAt: string | null;
    /** Why: the switch; null without a shift. Who: duty. Basis: plan-WP-11 D44. */
    switch: DutySwitch | null;
    /** Why: POST { status } of WP-11 (`console.duty.status`), as on the page of the shifts. Who: duty. Basis: plan-WP-11 D44. */
    statusUrl: string;
    /** Why: how many wait; a number and nothing else. Who: duty. Basis: spec/05 l.396. */
    waiting: number;
    /** Why: how many doctors are there. Who: duty. Basis: spec/05 l.396. */
    doctors: number;
    /** Why: the offer. Who: duty. Basis: D38. */
    offer: DutyOffer | null;
    /** Why: the patient after the yes. Who: duty. Basis: D39. */
    patient: DutyPatient | null;
    /** Why: the board of the shift; null without one. Who: duty. Basis: plan-WP-19 decision 20. */
    boardUrl: string | null;
    /** Why: the whole line; null for whoever supervises no running shift. Who: supervisor. Basis: route table. */
    lineUrl: string | null;
};

/** One patient of the line, as the supervisor sees it. */
export type LineRow = {
    /** Why: the row. Who: supervisor. Basis: spec/05 l.396. */
    entryId: string;
    /** Why: who waits; null when nobody gave a name. Who: supervisor. Basis: RL-08. */
    name: string | null;
    /** Why: video or audio. Who: supervisor. Basis: RL-08. */
    mode: BookingMode;
    /** Why: waits, is offered, has a doctor. Who: supervisor. Basis: RL-08. */
    state: 'waiting' | 'offered' | 'assigned';
    /** Why: stands first; the word is "first", never a sign. Who: supervisor. Basis: D40. */
    isFirst: boolean;
    /** Why: how long already. Who: supervisor. Basis: RL-08. */
    enteredAt: string;
    /** Why: when the money goes back by itself; null with a doctor. Who: supervisor. Basis: D38. */
    waitUntil: string | null;
    /** Why: the doctor who is asked or who said yes. Who: supervisor. Basis: RL-08. */
    doctorName: string | null;
    /** Why: since when the doctor has the patient. Who: supervisor. Basis: D41. */
    assignedAt: string | null;
    /** Why: nobody is left to ask, or the minutes after a yes are over: a person decides. Who: supervisor. Basis: D38, D41. */
    needsPerson: boolean;
    /** Why: the doctors this patient may be offered to now. Who: supervisor. Basis: D40. */
    offerTo: LineDoctor[];
    /** Why: POST { doctor_id, reason }; null unless the patient waits. Who: supervisor. Basis: D40. */
    offerUrl: string | null;
    /** Why: POST { reason }, "back in line"; null unless a doctor has the patient. Who: supervisor. Basis: D41. */
    backUrl: string | null;
    /** Why: POST { reason }, "did not take place", everything goes back; null unless a doctor has the patient. Who: supervisor. Basis: D41. */
    notTakenPlaceUrl: string | null;
    /** Why: the question of an emergency access (RL-03). Who: supervisor. Basis: plan-WP-19 decision 22. */
    emergencyUrl: string | null;
    /** Why: POST { reason }, answers FormAnswer: the form and the voice note. Who: supervisor of the shift. Basis: plan-WP-19 decision 20. */
    formUrl: string | null;
};

/** A doctor who is there and holds nobody. */
export type LineDoctor = {
    /** Why: the body of the offer. Who: supervisor. Basis: D40. */
    id: string;
    /** Why: the choice. Who: supervisor. Basis: D40. */
    name: string;
};

/** GET `console.duty.queue`, asked again every ten seconds. First in line first, twenty rows a page. */
export type DutyLinePage = {
    /** Why: the line. Who: supervisor. Basis: spec/05 l.396. */
    rows: LineRow[];
    /** Why: more patients. Who: supervisor. Basis: paging of every list. */
    nextUrl: string | null;
    /** Why: how many doctors are there, free or with a patient. Who: supervisor. Basis: spec/05 l.396. */
    doctors: number;
    /** Why: the own desk. Who: supervisor. Basis: route table. */
    deskUrl: string;
};

// ---------------------------------------------------------------- Group H, no-show: the key `noShow` of the office page of a booking

/** What the rule found, on the page of the office; absent (null) when nobody was judged. */
export type NoShowBlock = {
    /** Why: who did not come. Who: office. Basis: D41. */
    party: 'doctor' | 'patient';
    /** Why: when the rule found it. Who: office. Basis: D41. */
    detectedAt: string;
    /** Why: a person has overruled it, when. Who: office. Basis: D42. */
    overriddenAt: string | null;
    /** Why: who overruled it. Who: office. Basis: D42. */
    overriddenBy: string | null;
    /** Why: the reason. Who: office. Basis: D42. */
    overrideReason: string | null;
    /** Why: POST { party, refund_bp, reason }; null once the money is settled, without the key, and for the own side. Who: office. Basis: D42. */
    overrideUrl: string | null;
    /** Why: too late to overrule: more money back is a refund of its own. Who: office. Basis: D42. */
    isSettled: boolean;
    /** Why: the payment, where finance gives money back by hand; null before that and without the right. Support asks with `askRefundUrl` of the page. Who: office with `payments.refunds.issue`. Basis: D42, WP-13 D26. */
    refundUrl: string | null;
};

/** A doctor of the shift, for its supervisor. */
export type BoardMember = {
    id: string;
    name: string;
    status: DutySwitch;
};

/** component `console/duty/board` (DC-19, plan-WP-19 decision 20) */
export type DutyBoardPage = {
    /** Null: no shift of theirs runs now, and nothing below. */
    shift: { id: string; endsAt: string } | null;
    serverNow: string;
    counts: {
        waiting: number;
        offered: number;
        assigned: number;
        doctors: number;
    };
    /** A patient is offered to this doctor: the desk has the buttons. */
    hasOffer: boolean;
    isSupervisor: boolean;
    /** Empty for a duty doctor (RL-07), and so is `rows`. */
    members: BoardMember[];
    rows: LineRow[];
    /** More patients than fit here: the whole line has them. */
    hasMore: boolean;
    reasonMin: number;
    reasonMax: number;
    deskUrl: string;
    lineUrl: string | null;
};

/** The answer to a written reason: what the patient wrote and said before the consult, and nothing else of the record. */
export type FormAnswer = {
    questions: IntakeQuestion[];
    answers: IntakeAnswer[];
    voice: VoiceNote | null;
};
