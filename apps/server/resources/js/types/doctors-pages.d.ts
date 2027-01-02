// The props contract of every WP-11 page: the doctor console and the admin pages about doctors
// (plan-WP-11, piece 1K-b). The groups of round 2 build the pages against it and their controllers
// send exactly these keys (a Pest test renders each page and compares the keys).
//
// Rules that hold for every page here:
// - Every URL a page opens or posts to arrives as a prop, or it is null and the button is not shown.
//   A page never builds a URL and never hides something the server sent.
// - No page holds a byte of a document. A document has one kind of address, the signed link that dies
//   after `files.url_minutes` (decision 14). The link of a doctor's own PDF is there only while the
//   doctor may open it.
// - No page holds an NID number: it is not stored (decision 15).
// - The contact phone is on the doctor's own pages, and on AD-12 in `account` alone. A sign-in phone is always masked.
// - A number that somebody else also claims is told as the bare fact, never whose it is (decision 8).
// - Doctors never read the name of the staff member who decided something about them.
// - Money is whole taka as an integer. A moment is ISO 8601, a day is YYYY-MM-DD.
// - `version` goes back with the save as it came (`If-Match` or the field `version`). An old one is
//   answered with 409 `stale_write` and the page is visited again.
// - A staff write sends `reason`. `stepUp: true` says that a fresh second step is asked as well.
// Component names are the keys of DoctorsPageComponents at the end of this file.
import type { AuditEntry } from '@/kit/data/audit-trail';
import type { Paginated } from '@/kit/data/list-query';
import type { AuthProblem } from './auth-pages';

/** A moment as an ISO 8601 string from the server; the kit shows it in Dhaka time (BR-12). */
export type IsoTime = string;

/** A calendar day, YYYY-MM-DD, in Dhaka. */
export type IsoDay = string;

/** A wall-clock time in Dhaka, HH:MM, always on a 5 minute mark. */
export type ClockTime = string;

/** One text in both languages; the page picks by its locale. */
export type Bilingual = { bn: string; en: string };

/** What a staff write needs: a reason always, a fresh step-up when `stepUp` is true. */
export type StaffWrite = {
    url: string;
    stepUp: boolean;
};

export type DoctorStatus =
    | 'draft'
    | 'applied'
    | 'under_review'
    | 'changes_requested'
    | 'approved'
    | 'rejected'
    | 'suspended'
    | 'left';

/** What a reviewer meets. A draft was never sent: it is in no list, count, filter or page of a reviewer. */
export type SentApplicationStatus =
    | 'applied'
    | 'under_review'
    | 'changes_requested'
    | 'approved'
    | 'rejected'
    | 'suspended'
    | 'left';

export type CredentialStatus =
    | 'pending'
    | 'verified'
    | 'rejected'
    | 'expired'
    | 'superseded';

export type DoctorSex = 'female' | 'male' | 'other';

export type ConsultMode = 'video' | 'audio';

export type FeeKind = 'scheduled' | 'instant' | 'follow_up' | 'report_followup';

export type DocumentFormat = 'image/jpeg' | 'image/png' | 'application/pdf';

export type ShiftKind = 'instant_gp' | 'speciality' | 'chat_review';

export type ShiftStatus = 'planned' | 'active' | 'closed' | 'cancelled';

export type ShiftRole = 'duty_doctor' | 'supervisor';

/** 1 is Monday, 7 is Sunday (the ISO weekday the table holds). */
export type Weekday = 1 | 2 | 3 | 4 | 5 | 6 | 7;

export type SpecialityChoice = {
    id: string;
    name: Bilingual;
};

// ---------------------------------------------------------------- Shared parts

/** One degree (decision 12: at most 12). */
export type QualificationItem = {
    degree: string;
    institute: string | null;
    /** Optional; the form says "optional, shown on your public page" (decision 48). */
    year: number | null;
};

/** One speciality of a doctor; exactly one is the primary one. */
export type DoctorSpecialityItem = {
    id: string;
    name: Bilingual;
    isPrimary: boolean;
};

/** A kind of document as the upload form needs it (decision 15). */
export type DocumentTypeChoice = {
    code: string;
    name: Bilingual;
    /** Asked of THIS doctor: `RequiredDocuments` decides, with the speciality in mind (decision 20). */
    isRequired: boolean;
    accepts: DocumentFormat[];
    /** Never true for the NID. */
    hasNumber: boolean;
    hasExpiry: boolean;
};

/** The limits of one upload (decision 13), so that the page can say them before a file is sent. */
export type UploadLimits = {
    maxPictures: number;
    pictureMaxMb: number;
    pdfMaxMb: number;
    pdfMaxPages: number;
};

/** A stored document as its OWNER sees it (decision 14). */
export type OwnDocumentFile = {
    kind: 'picture' | 'pdf';
    /** The file name the owner gave; for a PDF only, null for a picture (it was drawn again). */
    name: string | null;
    sizeBytes: number;
    /** Pages of a PDF, null for a picture. */
    pageCount: number | null;
    uploadedAt: IsoTime;
    /** A PDF: until when the owner may open it, null once that time is over. A picture: always null. */
    openUntil: IsoTime | null;
    /** The signed link; null for a PDF whose time is over ("Only our reviewers can open this file now"). */
    link: string | null;
    /** No link because the virus scanner stands in the way; ABSENT otherwise (plan-WP-25 decision 25). */
    check?: 'waiting' | 'refused' | 'unchecked';
};

/** A credential as its OWNER sees it (DC-02, DC-03, DC-26). */
export type OwnCredential = {
    id: string;
    typeCode: string;
    typeName: Bilingual;
    status: CredentialStatus;
    /** The owner's own number; null when the type has none, and always null for the NID. */
    number: string | null;
    issuedOn: IsoDay | null;
    expiresOn: IsoDay | null;
    uploadedAt: IsoTime;
    /**
     * What the reviewer wrote TO the doctor on a refusal (`check_note` of a rejected credential); null in every other
     * status, so a note for colleagues never arrives here.
     */
    refusedReason: string | null;
    files: OwnDocumentFile[];
    /** DELETE; only for a pending credential of an application that can still be edited. */
    removeUrl: string | null;
};

/** A document the doctor still owes: a type that is asked for and has nothing accepted or waiting. */
export type MissingDocument = {
    typeCode: string;
    typeName: Bilingual;
};

/** The onboarding text (decision 9), in the language of the page. */
export type DoctorConsentText = {
    version: number;
    title: string;
    /** Plain text paragraphs. */
    body: string[];
    /** The mark "legal draft". */
    isDraft: boolean;
};

// ---------------------------------------------------------------- Sign-up (guest; group A, after 3b)

/** component `console/sign-up/start` (the entry "For doctors", then the code; decision 5) */
export type SignUpStartPageProps = {
    /** `doctors.registration_open`: false shows "closed" and no form. */
    isOpen: boolean;
    step: 'phone' | 'code';
    /** The documents every applicant is asked for, so that they are at hand. */
    documentsNeeded: Bilingual[];
    /** The number the person just typed, masked; null on the phone step. Says nothing about an account. */
    phoneMasked: string | null;
    codeLength: 6;
    resendAfterSeconds: number;
    /** Many people ask for codes today, so one may not come; the same for every number (plan-WP-15 decision 6). */
    manyAskForCodes?: boolean;
    problem: AuthProblem | null;
    /** `/dev/messages` on a developer PC in sample mode; null on every other server. */
    devMessagesUrl: string | null;
    actions: {
        /** POST { phone }, or { resend: true } for the number in the session: one answer whatever the number. Null while closed. */
        sendCode: string | null;
        /** POST { code }: the number is the one in the session. Null while closed. */
        verifyCode: string | null;
        signIn: string;
    };
};

/** component `console/sign-up/account` (needs the ticket of a proven number; decision 6) */
export type SignUpAccountPageProps = {
    phoneMasked: string;
    sexes: DoctorSex[];
    /** Language codes to choose 1 to 5 from. */
    languages: string[];
    pinLength: 6;
    problem: AuthProblem | null;
    actions: {
        /** POST { name, sex, languages, bmdc_number, pin, pin_confirmation }. */
        submit: string;
        /** POST: the ticket is spent. */
        cancel: string;
    };
};

// ---------------------------------------------------------------- Own application (applicant; group A)

/** component `console/application/form` (DC-02: the owner, while the application can be edited) */
export type ApplicationFormPageProps = {
    /** `rejected` only from the day the doctor may apply again (decision 11, R8 (1)). */
    status: 'draft' | 'changes_requested' | 'rejected';
    /** What the reviewer asked for or why the answer was no; null for a draft. */
    reviewerMessage: string | null;
    /** The day an application nobody touches is erased (`doctors.draft_keep_days`); null for `rejected`. */
    eraseOn: IsoDay | null;
    profile: {
        fullName: string;
        title: string | null;
        sex: DoctorSex;
        languages: string[];
        bioBn: string | null;
        bioEn: string | null;
        contactPhone: string | null;
        bmdcNumber: string;
    };
    qualifications: QualificationItem[];
    specialities: DoctorSpecialityItem[];
    /** The own photo behind a signed link; null while there is none. */
    photoUrl: string | null;
    credentials: OwnCredential[];
    /** Types not switched off; `isRequired` follows the specialities saved so far. */
    documentTypes: DocumentTypeChoice[];
    missingDocuments: MissingDocument[];
    /**
     * The ids of the accepted `credentials` that wait for a reviewer again when the doctor changes this (PapersToCheckAgain),
     * so that the page can say it before the save. `generalPractice`: the speciality ids that ask for no certificate.
     */
    checkedAgain: {
        name: string[];
        bmdcNumber: string[];
        degrees: string[];
        specialities: string[];
        generalPractice: string[];
    };
    consent: DoctorConsentText;
    choices: {
        sexes: DoctorSex[];
        languages: string[];
        specialities: SpecialityChoice[];
    };
    limits: {
        maxSpecialities: number;
        maxQualifications: number;
        maxCredentials: number;
        bioMaxChars: number;
        upload: UploadLimits;
    };
    actions: {
        /** PUT { name, title, sex, languages, bio_bn, bio_en, contact_phone, bmdc_number }. */
        saveProfile: string;
        /** PUT { qualifications }: the whole list. */
        saveQualifications: string;
        /** PUT { specialities, primary }: the whole list. */
        saveSpecialities: string;
        /** POST multipart { photo }. */
        uploadPhoto: string;
        /** POST multipart { type, number?, issued_on?, files } (pictures one by one, or one PDF). */
        uploadCredential: string;
        /** GET the page of the fee offers; null until that page exists. */
        feeOffers: string | null;
        /** POST { consent: true, consent_version } with an Idempotency-Key. */
        submit: string;
        /** POST { pin }: erases the draft and signs out. Null unless `draft`. */
        withdraw: string | null;
    };
    /** Why the PIN of `withdraw` was refused; the page itself has to send it, the shared prop is for the admin panel. */
    problem: AuthProblem | null;
};

/** component `console/application/status` (DC-03: the owner, while the application waits or is decided) */
export type ApplicationStatusPageProps = {
    status:
        | 'applied'
        | 'under_review'
        | 'approved'
        | 'rejected'
        | 'suspended'
        | 'left';
    submittedAt: IsoTime | null;
    /** When it was approved or rejected; null while it waits. Never by whom. */
    decidedAt: IsoTime | null;
    /** The reason of a rejection; null in every other status. */
    rejectedReason: string | null;
    /** A rejection: from when the doctor may send again (decision 11); null in every other status. */
    reapplyFrom: IsoTime | null;
    /** What was sent, with the own files under the rule of decision 14. */
    credentials: OwnCredential[];
    actions: {
        /** GET the page of the fee offers; null when the status allows none. */
        feeOffers: string | null;
        /** GET the console; null unless approved. */
        start: string | null;
    };
};

// ---------------------------------------------------------------- Own pages of a doctor (group A)

/** component `console/credentials/index` (DC-26: the doctor) */
export type CredentialsPageProps = {
    /** The consent page when a newer text waits (decision 46), else null. */
    consentDueUrl: string | null;
    credentials: (OwnCredential & {
        /** Ends within `doctors.credential_warn_days`. */
        isDueSoon: boolean;
        /** A verified credential with no renewal waiting: the upload sends `replaces_id`. */
        canRenew: boolean;
    })[];
    missingDocuments: MissingDocument[];
    documentTypes: DocumentTypeChoice[];
    limits: UploadLimits;
    /** POST multipart { type, replaces_id?, number?, issued_on?, files }. */
    actions: { upload: string };
};

/** component `console/consent/doctor` (the doctor, approved or suspended; decisions 9, 46) */
export type DoctorConsentPageProps = {
    consent: DoctorConsentText;
    /** The newest answer of this doctor; null when there is none. */
    given: { version: number; at: IsoTime } | null;
    /** The version above is the one that was given. */
    isCurrent: boolean;
    /** POST { consent: true, consent_version }. */
    actions: { give: string };
};

/** component `console/profile/edit` (the doctor; decision 47) */
export type DoctorProfilePageProps = {
    consentDueUrl: string | null;
    /** Live at once. */
    own: {
        languages: string[];
        contactPhone: string | null;
    };
    /** What the public page shows now. */
    live: {
        bioBn: string | null;
        bioEn: string | null;
        photoUrl: string | null;
    };
    /** The change that waits for a reviewer; null when none waits. */
    pending: {
        bioBn: string | null;
        bioEn: string | null;
        /** Behind a signed link; null when the photo does not change. */
        photoUrl: string | null;
        submittedAt: IsoTime;
    } | null;
    languageChoices: string[];
    limits: { bioMaxChars: number; pictureMaxMb: number };
    actions: {
        /** PUT { languages, contact_phone }. */
        saveOwn: string;
        /**
         * POST multipart { bio_bn?, bio_en?, photo?, remove_photo? }: takes the place of a change that waits. What it
         * does not name stays, the photo that waits too; remove_photo takes that photo away.
         */
        submitChange: string;
    };
};

// ---------------------------------------------------------------- Fee offers (decision 30; group C)

/** One step of an exchange, the same for both sides. */
export type FeeOfferStep = {
    id: string;
    madeBy: 'doctor' | 'admin';
    feeTaka: number;
    /** Set by the admin side only. */
    appliesFrom: IsoDay | null;
    /** Written for the other side; the form says so. */
    note: string | null;
    status: 'open' | 'accepted' | 'countered' | 'declined' | 'withdrawn';
    madeAt: IsoTime;
    answeredAt: IsoTime | null;
    /**
     * Only the reason of a decline, or the fixed words of a rejected application. A reason staff typed for the audit
     * (accept, counter, withdraw) is never sent.
     */
    answerReason: string | null;
    /** The agreed fee was withdrawn before it started (decision 26). */
    feeWithdrawnAt: IsoTime | null;
};

/** One exchange about one fee, its steps oldest first. */
export type FeeOfferThread = {
    id: string;
    speciality: Bilingual;
    mode: ConsultMode;
    steps: FeeOfferStep[];
};

/** component `console/fee-offers/index` (the owner, applicant or doctor) */
export type FeeOffersPageProps = {
    consentDueUrl: string | null;
    /** Newest exchange first. */
    threads: FeeOfferThread[];
    /** The primary speciality an offer is made for; null: choose one first (422 `speciality_first`). */
    speciality: Bilingual | null;
    modes: ConsultMode[];
    bounds: { minTaka: number; maxTaka: number };
    /** False: "after approval" (409 `doctor_not_approved`). */
    canAccept: boolean;
    actions: {
        /** POST { mode, fee_taka, note? }; null while an offer is open or the status allows none. */
        propose: string | null;
        /** POST { answer, fee_taka?, reason? } to the open offer of the admin side; else null. */
        answer: string | null;
        /** DELETE the own open offer; else null. */
        withdraw: string | null;
    };
};

// ---------------------------------------------------------------- Weekly plan (DC-17; group D)

/** One working block (decision 32). */
export type PlanBlock = {
    weekday: Weekday;
    start: ClockTime;
    end: ClockTime;
    slotMinutes: number;
    modes: ConsultMode[];
    /** Null: the primary speciality. */
    specialityId: string | null;
    validFrom: IsoDay;
    validTo: IsoDay | null;
};

/** One leave, break, extra time or block of staff that is not over. */
export type PlanException = {
    id: string;
    kind: 'leave' | 'break' | 'extra_hours' | 'blocked';
    startsAt: IsoTime;
    endsAt: IsoTime;
    /**
     * Sent only to the side that wrote it (`created_by`): the doctor reads own notes, staff read what staff wrote. Else
     * null; the kind and the times are there for both.
     */
    note: string | null;
    /** Extra hours only. */
    slotMinutes: number | null;
    modes: ConsultMode[] | null;
    specialityId: string | null;
    /** DELETE; null for one the reader may not remove. */
    removeUrl: string | null;
};

/** A held or booked time that no longer fits the plan (decision 35). No word about the patient. */
export type KeptConsult = {
    startsAt: IsoTime;
    endsAt: IsoTime;
    status: 'held' | 'booked';
    /** Days off, a block or a suspension: the patient was told. False after a changed plan: the consult takes place. */
    cannotCome: boolean;
};

/** A speciality of the doctor in the plan. */
export type PlanSpeciality = {
    id: string;
    name: Bilingual;
    /** False when it is switched off: hours in it give no times to book. */
    isActive: boolean;
};

/** The plan with what the editor needs, the same for the doctor and for staff. */
export type WeeklyPlan = {
    /** `doctor_calendars.version`, sent back with the save. */
    version: number;
    blocks: PlanBlock[];
    exceptions: PlanException[];
    keptConsults: KeptConsult[];
    /** The doctor's own specialities. */
    specialities: PlanSpeciality[];
    /** `consult.default_minutes` for this doctor. */
    defaultSlotMinutes: number;
    /** The days a new plan may start on: today to the last day of the horizon. */
    effectiveFrom: { first: IsoDay; last: IsoDay };
    maxBlocks: number;
};

/** component `console/schedule/index` (DC-17: the doctor) */
export type SchedulePageProps = {
    consentDueUrl: string | null;
    plan: WeeklyPlan;
    actions: {
        /** POST { effective_from, blocks }: SchedulePreviewAnswer, nothing is saved. */
        preview: string;
        /** PUT { effective_from, blocks } with the version. */
        save: string;
        /** POST { kind, starts_at, ends_at, note?, slot_minutes?, modes?, speciality_id? }. */
        addException: string;
    };
};

/** The JSON answer of `preview`. */
export type SchedulePreviewAnswer = {
    timesRemoved: number;
    timesAdded: number;
    keptConsults: KeptConsult[];
};

// ---------------------------------------------------------------- Own shifts and duty (DC-18; groups E1, E2)

/** A doctor who can be named for a seat: the name and nothing else. */
export type ShiftDoctorChoice = {
    doctorId: string;
    name: string;
    /** Only the roles the reader has a seat for or may fill. */
    roles: ShiftRole[];
};

/** The parts of a shift every reader of it sees. */
export type ShiftFacts = {
    id: string;
    kind: ShiftKind;
    /** Only for the kind `speciality`. */
    speciality: Bilingual | null;
    startsAt: IsoTime;
    endsAt: IsoTime;
    status: ShiftStatus;
};

/** A request about the reader's OWN seat (decision 45; E2's part). */
export type OwnSwapRequest = {
    kind: 'swap' | 'give_up';
    /** The form says who reads it: the named colleague, the supervisor and operations. */
    note: string | null;
    /** The colleague the reader named; null for an open request. */
    colleagueName: string | null;
    colleagueAnswer: 'waiting' | 'accepted' | 'declined' | null;
    status:
        | 'open'
        | 'approved'
        | 'declined'
        | 'colleague_declined'
        | 'withdrawn'
        | 'closed'
        | 'expired';
    /** Only for `declined` and `closed`; null for `approved`, whatever staff typed for the audit. Never by whom. */
    decidedReason: string | null;
    /** DELETE; null unless open. */
    withdrawUrl: string | null;
};

/** One shift of the reader in the week shown. */
export type OwnShift = {
    shift: ShiftFacts;
    myRole: ShiftRole;
    supervisorName: string | null;
    /** The newest request about this seat; null when there is none. */
    swapRequest: OwnSwapRequest | null;
    /** POST { kind, to_doctor_id?, note? }; null when no request can be made now. */
    requestSwapUrl: string | null;
};

/** A request in which a colleague named the reader (E2's part). */
export type SwapAsk = {
    shift: ShiftFacts;
    role: ShiftRole;
    requesterName: string;
    kind: 'swap' | 'give_up';
    /** The form says who reads it: the named colleague, the supervisor and operations. */
    note: string | null;
    /** Of the request: the colleague is asked again when the shift gets new times, and an older page is then stale. */
    version: string;
    /** POST { answer: 'accept' | 'decline', version }. */
    answerUrl: string;
};

/** An open request as those who decide read it: a shift's supervisor on DC-18, operations on AD-14. */
export type SwapDecisionRow = {
    id: string;
    /** Of the request: it moves when the shift gets new times, and a decision from an older page is then stale. */
    version: string;
    shift: ShiftFacts;
    role: ShiftRole;
    requesterName: string;
    /** Gives the seat away, so the form does not offer them for it. */
    requesterDoctorId: string | null;
    kind: 'swap' | 'give_up';
    /** The form says who reads it: the named colleague, the supervisor and operations. */
    note: string | null;
    colleagueName: string | null;
    colleagueAnswer: 'waiting' | 'accepted' | 'declined' | null;
    requestedAt: IsoTime;
    /** The decision must name a colleague: the request is open. */
    needsColleague: boolean;
    /** POST { decision, doctor_id?, reason?, version }; null while the named colleague has not accepted, and for the reader's own. */
    decideUrl: string | null;
};

/** Why the doctor of a seat cannot work: the seat counts as empty. For operations only. */
export type SeatProblem = 'not_approved' | 'credentials_end' | 'login_locked';

/** One seat as a planner sees it. */
export type ShiftSeat = {
    memberId: string;
    doctorName: string;
    role: ShiftRole;
    /** DELETE with the version; null when the reader may not take this doctor off. */
    removeUrl: string | null;
    /** Sent on AD-14 only; a supervisor is never told. */
    cannotWork?: SeatProblem | null;
};

/** A shift the reader supervises (decision 42: only its duty doctors, never its times). */
export type SupervisedShift = {
    shift: ShiftFacts;
    version: string;
    seats: ShiftSeat[];
    /** POST { doctor_id, role: 'duty_doctor' } with the version; null once the shift is over. */
    addMemberUrl: string | null;
};

/** component `console/shifts/index` (DC-18: a doctor who is on published shifts) */
export type ShiftsPageProps = {
    consentDueUrl: string | null;
    week: { monday: IsoDay; previousUrl: string; nextUrl: string };
    duty: {
        /** On a published shift now, by the clock (decision 40). */
        isOnShift: boolean;
        shiftEndsAt: IsoTime | null;
        availability: 'off' | 'available' | 'away' | 'busy' | null;
        /** Why the switch is off; null when it can be used. */
        blockedBy:
            | 'not_on_shift'
            | 'suspended'
            | 'registration_ended'
            | 'doctor_consent_required'
            | 'in_consult'
            | null;
        /** POST { status: 'available' | 'break' | 'off' }; null when `blockedBy` is set. */
        setUrl: string | null;
    };
    shifts: OwnShift[];
    /** Requests that wait for the reader's yes or no. */
    swapAsks: SwapAsk[];
    /**
     * Everybody who holds a duty role the reader has a seat in and may work now (approved, registration in date today),
     * never the reader. NOT narrowed by the shown week, other shifts or bookings: the list would tell them. Empty when the reader has no seat
     * to hand over.
     */
    colleagues: ShiftDoctorChoice[];
    /** Empty for a doctor who supervises no shift of this week. */
    supervised: SupervisedShift[];
    /** Doctors a supervisor can put on a shift; empty when `supervised` and `swapDecisions` are empty. */
    seatChoices: ShiftDoctorChoice[];
    /** Open requests on shifts the reader supervises, never the reader's own. */
    swapDecisions: SwapDecisionRow[];
};

// ---------------------------------------------------------------- Applications (AD-10, AD-11; group B)

/** One application of the queue, oldest first. The reader's own: `reviewerName` null, `hasNumberClash` false. */
export type ApplicationRow = {
    name: string;
    status: SentApplicationStatus;
    specialities: Bilingual[];
    submittedAt: IsoTime | null;
    /** Who pressed "start review" (decision 20); null before that. */
    reviewerName: string | null;
    /** Another application that was sent, or a doctor, has this BMDC number: the fact alone. */
    hasNumberClash: boolean;
    showUrl: string;
};

/** One credential renewal that waits (decision 17). */
export type RenewalRow = {
    doctorName: string;
    typeName: Bilingual;
    uploadedAt: IsoTime;
    /** End of the credential that is valid now; null when none is. */
    currentExpiresOn: IsoDay | null;
    /** Days until this doctor starts losing free times; 0 or less: it has begun. Null when it is no registration. */
    daysUntilTimesLost: number | null;
    /** AD-12, credentials tab. */
    showUrl: string;
};

/** One change of a public profile that waits (decision 47). */
export type ProfileChangeRow = {
    doctorName: string;
    changes: ('bio' | 'photo')[];
    submittedAt: IsoTime;
    /** AD-12, profile tab. */
    showUrl: string;
};

/** One approved doctor with a document that is asked for and not there (decision 20). */
export type DocumentMissingRow = {
    doctorName: string;
    missing: Bilingual[];
    showUrl: string;
};

/** component `admin/doctor-applications/index` (AD-10; key `doctors.applications.decide`) */
export type DoctorApplicationsPageProps = {
    tab: 'applications' | 'renewals' | 'profile_changes' | 'documents_missing';
    tabs: {
        key:
            | 'applications'
            | 'renewals'
            | 'profile_changes'
            | 'documents_missing';
        count: number;
        url: string;
    }[];
    /** Only the list of the open tab is sent; the other three are null. */
    applications: Paginated<ApplicationRow> | null;
    renewals: Paginated<RenewalRow> | null;
    profileChanges: Paginated<ProfileChangeRow> | null;
    documentsMissing: Paginated<DocumentMissingRow> | null;
    filters: {
        status: SentApplicationStatus | null;
        speciality: string | null;
        waitingSince: IsoDay | null;
        numberClash: boolean | null;
    };
    /** For the speciality filter. */
    specialities: SpecialityChoice[];
};

/** A stored document as a reviewer sees it: no file name, because the sender typed it. */
export type ReviewFile = {
    kind: 'picture' | 'pdf';
    sizeBytes: number;
    pageCount: number | null;
    /**
     * The signed link; only while a review is open: the credential is `pending` AND the doctor is `applied`,
     * `under_review`, `approved` or `suspended`. Else null (then `askLink`).
     */
    link: string | null;
    /** POST { reason }: ReviewFileLinkAnswer; null while `link` or `check` is given. */
    askLink: string | null;
    /** No link and no `askLink` because the virus scanner stands in the way; ABSENT otherwise (plan-WP-25 decision 25). */
    check?: 'waiting' | 'refused' | 'unchecked';
    /** The reader opened it before; a reminder, no wall. Null on the own record. */
    isOpened: boolean | null;
};

/** The JSON answer of `askLink`. */
export type ReviewFileLinkAnswer = {
    url: string;
};

/** A credential as a reviewer sees it (keys `doctors.applications.decide` or `doctors.credentials.approve`). */
export type ReviewCredential = {
    id: string;
    typeCode: string;
    typeName: Bilingual;
    isRequired: boolean;
    status: CredentialStatus;
    /** In full: the reviewer compares it with the register. Always null for the NID. */
    number: string | null;
    issuedOn: IsoDay | null;
    expiresOn: IsoDay | null;
    hasExpiry: boolean;
    uploadedAt: IsoTime;
    /** A verified document: a note for colleagues. A rejected one: the text the doctor reads. The form says which. */
    checkNote: string | null;
    /** True for a renewal of an older credential. */
    isRenewal: boolean;
    /** It waits, and a reviewer accepted it before the name or the number changed. False on the own record. */
    wasAccepted: boolean;
    /** The number of a waiting or accepted registration against the claimed one; `none`: one is missing. Else null, and on the own record. */
    numberMatch: 'same' | 'other' | 'none' | null;
    files: ReviewFile[];
};

/** One decision about an application (append-only; decision 20). */
export type ApprovalReview = {
    decision: 'approve' | 'reject' | 'request_changes';
    reason: string | null;
    /** The items as they were ticked, with the words of that day. */
    checklist: { text: string; isTicked: boolean }[];
    reviewerName: string;
    decidedAt: IsoTime;
};

/** The two marks of a recovered login (decision 50). */
export type AccountRecovery = {
    phoneChangedAt: IsoTime | null;
    phoneChangedBy: string | null;
    secondStepResetAt: IsoTime | null;
    secondStepResetBy: string | null;
};

/** component `admin/doctor-applications/show` (AD-11; key `doctors.applications.decide`) */
export type DoctorApplicationPageProps = {
    version: string;
    status: SentApplicationStatus;
    submittedAt: IsoTime | null;
    /** Who pressed "start review". */
    reviewerName: string | null;
    /** Another application that was sent, or a doctor, has this BMDC number: the fact alone. */
    hasNumberClash: boolean;
    applicant: {
        fullName: string;
        title: string | null;
        bmdcNumber: string;
        sex: DoctorSex;
        languages: string[];
        bioBn: string | null;
        bioEn: string | null;
        /** Behind a signed link. */
        photoUrl: string | null;
        isSample: boolean;
    };
    qualifications: QualificationItem[];
    specialities: DoctorSpecialityItem[];
    credentials: ReviewCredential[];
    /** What stands between this application and an approval. */
    missingDocuments: MissingDocument[];
    /** The onboarding text was accepted in its newest version. */
    isConsentCurrent: boolean;
    /** `doctors.approval_checklist`: `key` goes back with the tick. */
    checklist: { key: string; text: string }[];
    /** Newest first. */
    reviews: ApprovalReview[];
    /** `doctors.approval.second_approver` (decision 21); null while the setting is off. */
    secondApproval: {
        /** Who approved first in this round; null when nobody has yet. */
        firstApprovedBy: string | null;
        /** The reader gave the first yes: another person must give the second. */
        isFirstApprover: boolean;
        /** What the first one chose for each document that still waits: it counts where the second one leaves it out. */
        firstChoices: {
            credentialId: string;
            decision: 'verified' | 'rejected';
            issuedOn: IsoDay | null;
            expiresOn: IsoDay | null;
        }[];
    } | null;
    /**
     * The never-self rule refuses the reader (decision 21). Then `reviewerName`, `secondApproval`, `retention`, every
     * `checkNote` and every write are null, `reviews` is empty and `hasNumberClash` is false.
     */
    isOwnApplication: boolean;
    /** Only for a rejected application (decision 11). */
    retention: {
        rejectedAt: IsoTime;
        reapplyFrom: IsoTime;
        eraseAfter: IsoTime;
        /** The latest day that can be chosen (`retention.doctor_applications.max_keep_years`). */
        latestEraseAfter: IsoTime;
        /** The day has come and the application is still there. The page says so, and never why. */
        notErasedYet: boolean;
        /** Who set other days than the settings give, and why; null when nobody did. */
        changed: { by: string; reason: string } | null;
        /** PUT { reapply_allowed_from?, erase_after?, reason } with the version. */
        save: StaffWrite;
    } | null;
    actions: {
        /** POST with the version; null unless `applied`. */
        startReview: string | null;
        /** POST { decision, checklist, credentials, reason? } with the version; null when it cannot be decided. */
        decide: StaffWrite | null;
        /** The page of this person with the card `account`, which resets the PIN; null without a key of that card and on the own row. */
        resetSecondStep: string | null;
        back: string;
    };
};

// ---------------------------------------------------------------- Doctors (AD-12; the shell: lead)

/** One doctor of the list: public facts and the state of the work, nothing of a document. */
export type DoctorRow = {
    name: string;
    title: string | null;
    bmdcNumber: string;
    specialities: Bilingual[];
    status: 'approved' | 'suspended' | 'left';
    isHidden: boolean;
    isBookable: boolean;
    /** End of the verified registration; null when there is none. */
    credentialsValidUntil: IsoDay | null;
    /** Null without `doctors.applications.decide`, `doctors.credentials.approve` or `doctors.doctors.suspend`. */
    hasRenewalWaiting: boolean | null;
    /** Null without `doctors.applications.decide`, `doctors.credentials.approve` or `doctors.doctors.suspend`. */
    isDocumentMissing: boolean | null;
    isSample: boolean;
    showUrl: string;
};

/** component `admin/doctors/index` (AD-12; any of the seven keys of the nav item) */
export type DoctorsIndexPageProps = {
    doctors: Paginated<DoctorRow>;
    filters: {
        status: 'approved' | 'suspended' | 'left' | null;
        speciality: string | null;
        bookable: boolean | null;
        expiring: boolean | null;
    };
    /** For the speciality filter. */
    specialities: SpecialityChoice[];
    /**
     * R9 (a), for a PIN reset of an applicant who never sent anything. POST { phone, reason } with the EXACT sign-in number
     * of a doctor account: it goes on to that one page, or says "nothing found", also for the number of a patient, a staff
     * member or an erased application; never a list. Null without `foundation.second_step.reset`.
     */
    findByPhone: StaffWrite | null;
};

export type DoctorTabKey =
    | 'profile'
    | 'credentials'
    | 'schedule'
    | 'fees'
    | 'duty'
    | 'history';

/** A published shift that needs another supervisor before the doctor can leave (decision 23). */
export type SupervisedShiftNotice = {
    id: string;
    startsAt: IsoTime;
    endsAt: IsoTime;
    /** That week of the roster; null without the key `doctors.roster.manage`. */
    rosterUrl: string | null;
};

/** Tab `profile` (key `doctors.applications.decide`; group B). */
export type DoctorProfileTab = {
    sex: DoctorSex;
    languages: string[];
    bioBn: string | null;
    bioEn: string | null;
    photoUrl: string | null;
    qualifications: QualificationItem[];
    specialities: DoctorSpecialityItem[];
    /** The change that waits (decision 47); null when none waits. */
    pendingChange: {
        bioBn: string | null;
        bioEn: string | null;
        /** Behind a signed link. */
        photoUrl: string | null;
        submittedAt: IsoTime;
        /** POST { decision, reason? } with the version; null when it is the reader's own. */
        decideUrl: string | null;
    } | null;
    choices: {
        sexes: DoctorSex[];
        languages: string[];
        specialities: SpecialityChoice[];
        maxSpecialities: number;
    };
    actions: {
        /** PATCH { name, title, sex, qualifications, reason } with the version. */
        saveIdentity: string | null;
        /** PUT { specialities, primary, reason } with the version. */
        saveSpecialities: string | null;
        /** POST { bmdc_number, reason } with the version. All three are null on the own record and for a doctor who left. */
        correctBmdc: StaffWrite | null;
    };
};

/** Tab `credentials` (keys `doctors.applications.decide` or `doctors.credentials.approve`; group B). */
export type DoctorCredentialsTab = {
    credentials: (ReviewCredential & {
        version: string;
        /** POST { decision, issued_on?, expires_on?, note?, reason? }; null when the reader may not decide it. */
        decide: StaffWrite | null;
        /** PATCH { issued_on?, expires_on?, reason, version }: only for an accepted document. */
        correctDates: StaffWrite | null;
    })[];
    missingDocuments: MissingDocument[];
    /** Documents that are over and were folded away: the address shows them all. */
    older: { count: number; url: string } | null;
    /** What stands after the last day; null when nothing does, on the own record, and for a doctor who left. */
    afterEnd: {
        /** Null: no registration holds now. */
        until: IsoDay | null;
        /** The first 50; `slotCount` counts them all. */
        slots: { id: string; startsAt: IsoTime; endsAt: IsoTime }[];
        slotCount: number;
        shifts: {
            id: string;
            startsAt: IsoTime;
            endsAt: IsoTime;
            rosterUrl: string | null;
        }[];
    } | null;
};

/** Tab `history` (keys `doctors.applications.decide` or `doctors.doctors.suspend`; group B). */
export type DoctorHistoryTab = {
    /** Newest first. */
    statuses: {
        from: DoctorStatus | null;
        to: DoctorStatus;
        at: IsoTime;
        /** Work name of a staff member; null for the doctor's own step and for the system. */
        by: string | null;
        /** Null without the key `doctors.applications.decide`, unless the move is into or out of `suspended`, or to `left`. */
        reason: string | null;
    }[];
    /** Null without the key `doctors.applications.decide`: the ticks and reasons are the reviewers' own. */
    reviews: ApprovalReview[] | null;
    /** Cursor mode, newest first: only the actions the reader's own keys cover (R9), each key asked on the server. */
    audit: Paginated<AuditEntry>;
};

/** One fee in force or waiting for its day (decision 26). */
export type FeeRow = {
    id: string;
    kind: FeeKind;
    mode: ConsultMode;
    feeTaka: number;
    validFrom: IsoTime;
    /** The fee has not started yet. */
    isFuture: boolean;
    /** DELETE { reason }; only for a fee that has not started. */
    withdraw: StaffWrite | null;
};

/** Tab `fees` (key `payments.settings.change`; group C). */
export type DoctorFeesTab = {
    /** One entry for each speciality of the doctor, then each one the doctor no longer has while an own fee is left. */
    specialities: {
        id: string;
        name: Bilingual;
        isPrimary: boolean;
        /** False: the doctor no longer has it. A waiting fee can be withdrawn, none can be set. */
        isCurrent: boolean;
        /** The doctor's own fees. */
        ownFees: FeeRow[];
        /** What applies where the doctor has none. */
        specialityFees: { kind: FeeKind; mode: ConsultMode; feeTaka: number }[];
    }[];
    bounds: { minTaka: number; maxTaka: number };
    startDays: { first: IsoDay; last: IsoDay };
    threads: FeeOfferThread[];
    actions: {
        /** POST { speciality_id, booking_kind, mode, fee_taka, starts_on?, reason }; null when not approved or the reader's own. */
        setFee: StaffWrite | null;
        /** POST { mode, fee_taka, applies_from, note?, reason }; null while an offer is open. */
        makeOffer: StaffWrite | null;
        /** POST { answer, fee_taka?, applies_from?, reason } to the doctor's open offer; else null. */
        answerOffer: StaffWrite | null;
        /** DELETE { reason } the open offer of the admin side; else null. */
        withdrawOffer: StaffWrite | null;
    };
};

/** Tab `schedule` (key `doctors.schedules.edit_any`; group D). */
export type DoctorScheduleTab = {
    plan: WeeklyPlan;
    actions: {
        /** PUT { effective_from, blocks, reason } with the version. */
        save: string;
        /** POST { kind, starts_at, ends_at, note?, slot_minutes?, modes?, reason }. */
        addException: string;
    };
};

/** Tab `duty` (keys `foundation.roles.manage` or `doctors.roster.manage`; group E1). */
export type DoctorDutyTab = {
    roles: ('DUT' | 'SUP')[];
    /** The hash of the active roles, sent back as `expected`. */
    rolesVersion: string;
    /** Live shifts that have not ended, soonest first. */
    shifts: {
        shift: ShiftFacts;
        role: ShiftRole;
        cannotWork?: SeatProblem | null;
        /** The roles nobody on this shift can fill now. */
        lacks?: ShiftRole[];
    }[];
    /** PUT { roles, expected, reason }; null without `foundation.roles.manage`, unless approved, or on oneself. */
    saveRoles: StaffWrite | null;
};

/**
 * component `admin/doctors/show` (AD-12; any of the seven keys; each tab only with its own). The reader's own row (the
 * never-self rule): `history` is not named in `tabs`; `account`, `status`, `approvedBy` and every `checkNote` are null.
 */
export type DoctorShowPageProps = {
    version: string;
    doctor: {
        name: string;
        title: string | null;
        bmdcNumber: string;
        /**
         * Not approved yet: the page opens only with `payments.settings.change`, `foundation.roles.manage` or
         * `foundation.second_step.reset`; the only tab is `fees` (with its key), `status` is null, `account` follows its
         * own keys.
         */
        status: DoctorStatus;
        isHidden: boolean;
        isBookable: boolean;
        credentialsValidUntil: IsoDay | null;
        /**
         * When the application was approved and by whom; the name is null without `doctors.applications.decide`,
         * `doctors.doctors.suspend` or `foundation.roles.manage`.
         */
        approvedAt: IsoTime | null;
        approvedBy: string | null;
        isSample: boolean;
    };
    /** The tabs the reader may open, in order; a tab without the key is not named at all. */
    tabs: { key: DoctorTabKey; url: string }[];
    tab: DoctorTabKey | null;
    /** Only the open tab is sent; the other five are null. */
    profile: DoctorProfileTab | null;
    credentials: DoctorCredentialsTab | null;
    schedule: DoctorScheduleTab | null;
    fees: DoctorFeesTab | null;
    duty: DoctorDutyTab | null;
    history: DoctorHistoryTab | null;
    /** Null without the key `doctors.doctors.suspend`, for the reader's own row and before the approval. */
    status: {
        /** PATCH { action, reason } with the version. */
        save: StaffWrite;
        /** What can be done now; empty for a doctor who left. */
        allowed: ('suspend' | 'reinstate' | 'hide' | 'unhide' | 'mark_left')[];
        /** While it is not empty, "mark as left" is off. */
        supervisedShifts: SupervisedShiftNotice[];
    } | null;
    /** Null without `foundation.roles.manage` and without `foundation.second_step.reset` (decision 50), and for the reader's own row. */
    account: {
        signInPhoneMasked: string;
        /** For the call-back before a number is changed (decision 50). Null without the key `foundation.roles.manage`. */
        contactPhone: string | null;
        recovery: AccountRecovery;
        /** The login is locked and nobody can sign in with it, as a rule by the link "this was not me"; null when it is not. */
        lock: {
            /** Null when the row of that moment is not kept any more. */
            since: IsoTime | null;
            /** Goes back as `version` with `unlock`: it changes with every lock and with the number. */
            version: string;
            /** POST { reason }; null without `foundation.users.unlock`. Refused to whoever changed the number before the lock. */
            unlock: StaffWrite | null;
        } | null;
        /** Goes back as `version` with `changePhone`: it changes with the number alone, not with the row of the doctor. */
        phoneVersion: string;
        /** The same for `resetSecondStep`. */
        secondStepVersion: string;
        /** POST { phone, phone_confirmation, reason }; null without the key or on oneself. */
        changePhone: StaffWrite | null;
        /** POST { reason }; null without the key or on oneself. */
        resetSecondStep: StaffWrite | null;
    } | null;
    actions: {
        back: string;
        /** GET the numbers of this doctor (WP-19); null for whoever may not see them. */
        performance?: string | null;
    };
};

// ---------------------------------------------------------------- Document types (decision 15; group B)

export type DocumentTypeRow = {
    code: string;
    name: Bilingual;
    isRequired: boolean;
    requiredWhen: 'always' | 'non_gp_speciality';
    accepts: DocumentFormat[];
    /** Never true for `nid`: the switch is off and the save answers 422. */
    hasNumber: boolean;
    hasExpiry: boolean;
    sort: number;
    isActive: boolean;
    /** The BMDC registration: always required, always on. */
    isLocked: boolean;
    version: string;
    /** PATCH { name_bn, name_en, is_required, required_when, accepts, has_number, has_expiry, sort, is_active, reason }. */
    save: StaffWrite;
};

/** component `admin/doctor-document-types/index` (key `doctors.specialities.manage`) */
export type DocumentTypesPageProps = {
    types: DocumentTypeRow[];
    formats: DocumentFormat[];
    actions: {
        /** POST, the fields of a row. */
        create: StaffWrite;
        /** The other tabs of AD-13. */
        specialities: string;
    };
};

// ---------------------------------------------------------------- Specialities and fees (AD-13; group C)

export type DepartmentRow = {
    id: string;
    name: Bilingual;
    sort: number;
    isActive: boolean;
    version: string;
    /** PATCH { name_bn, name_en, sort, is_active, reason? } with the version. */
    saveUrl: string;
};

export type SpecialityRow = {
    id: string;
    name: Bilingual;
    departmentId: string | null;
    isGp: boolean;
    sort: number;
    isActive: boolean;
    /** Approved or suspended doctors who have it as the primary one: above 0 it cannot be switched off. */
    primaryDoctorCount: number;
    version: string;
    /** PATCH { name_bn, name_en, department_id, is_gp, sort, is_active, reason? } with the version. */
    saveUrl: string;
};

export type SpecialityFeeGrid = {
    id: string;
    name: Bilingual;
    fees: FeeRow[];
    /** It has doctors and no fee for a scheduled consult: they get no free times (decision 29). */
    isScheduledFeeMissing: boolean;
    /** POST { booking_kind, mode, fee_taka, starts_on?, reason }. */
    setFee: StaffWrite;
};

/** component `admin/specialities/index` (AD-13; each block only with its key) */
export type SpecialitiesPageProps = {
    /** Null without the key `doctors.specialities.manage`. */
    catalogue: {
        departments: DepartmentRow[];
        specialities: SpecialityRow[];
        /** POST. */
        createDepartment: string;
        /** POST. */
        createSpeciality: string;
        documentTypes: string;
    } | null;
    /** Null without the key `payments.settings.change`. */
    fees: {
        grids: SpecialityFeeGrid[];
        bounds: { minTaka: number; maxTaka: number };
        startDays: { first: IsoDay; last: IsoDay };
    } | null;
};

// ---------------------------------------------------------------- Roster (AD-14; groups E1, E2)

/** One shift of the week as operations plan it. */
export type RosterShift = {
    shift: ShiftFacts;
    version: string;
    /** False: a draft, doctors do not see it. */
    isPublished: boolean;
    seats: ShiftSeat[];
    /** A draft: the free times each doctor on it would lose (decision 41); empty once published. */
    freeTimesRemoved: { doctorName: string; count: number }[];
    /** Null when the shift has started, is cancelled, or the step is not possible. */
    actions: {
        /** PATCH { kind, speciality_id?, starts_at, ends_at, reason } with the version. */
        save: string | null;
        /** DELETE { reason }: a draft only. */
        remove: string | null;
        /** POST { doctor_id, role, reason } with the version. */
        addMember: string | null;
        /** POST { confirm, reason } with the version. */
        publish: string | null;
        /** POST { reason } with the version. */
        cancel: string | null;
    };
};

/** component `admin/roster/index` (AD-14; key `doctors.roster.manage`) */
export type RosterPageProps = {
    week: { monday: IsoDay; previousUrl: string; nextUrl: string };
    tab: 'week' | 'swap_requests';
    shifts: RosterShift[];
    /** Doctors who hold a duty role. */
    seatChoices: ShiftDoctorChoice[];
    specialities: SpecialityChoice[];
    /** `shifts.max_hours`. */
    maxHours: number;
    /** After "copy week": who was left out and why, shown once and never in the address; null otherwise. */
    leftOut:
        | {
              doctorName: string;
              startsAt: IsoTime;
              reason:
                  | 'role_missing'
                  | 'speciality_missing'
                  | 'not_approved'
                  | 'credentials_end'
                  | 'shift_overlap'
                  | 'slot_clash';
          }[]
        | null;
    /** Open requests of every coming shift, soonest shift first (E2's part). Filled for `tab: 'swap_requests'` only, else empty. */
    swapRequests: SwapDecisionRow[];
    actions: {
        /** POST { kind, speciality_id?, starts_at, ends_at, reason }. */
        createShift: string;
        /** POST { from, to, reason }. */
        copyWeek: string;
    };
};

/** Every WP-11 Inertia component and its props: the arbiter for the wiring tests. */
export type DoctorsPageComponents = {
    'console/sign-up/start': SignUpStartPageProps;
    'console/sign-up/account': SignUpAccountPageProps;
    'console/application/form': ApplicationFormPageProps;
    'console/application/status': ApplicationStatusPageProps;
    'console/credentials/index': CredentialsPageProps;
    'console/consent/doctor': DoctorConsentPageProps;
    'console/profile/edit': DoctorProfilePageProps;
    'console/fee-offers/index': FeeOffersPageProps;
    'console/schedule/index': SchedulePageProps;
    'console/shifts/index': ShiftsPageProps;
    'admin/doctor-applications/index': DoctorApplicationsPageProps;
    'admin/doctor-applications/show': DoctorApplicationPageProps;
    'admin/doctors/index': DoctorsIndexPageProps;
    'admin/doctors/show': DoctorShowPageProps;
    'admin/doctor-document-types/index': DocumentTypesPageProps;
    'admin/specialities/index': SpecialitiesPageProps;
    'admin/roster/index': RosterPageProps;
};
