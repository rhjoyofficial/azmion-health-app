// The props contract of every WP-07 sign-in and security page (plan-WP-07 step 1, written by the lead).
// Group E builds the pages against it with stub props; group C's controllers send exactly these keys
// (a Pest test renders each Inertia page and checks the component name and the prop keys, step 4).
// Every URL a page posts to arrives as a prop: the pages never build a URL themselves, so they work
// before the routes exist and never carry a ticket, a code or a phone number in a URL.
// Phones reach the browser masked only (last 3 digits, `*******678`), except the number the person
// is typing right now. No prop ever holds a code, a PIN, a ticket, a trust token or a TOTP secret,
// with two named exceptions: the TOTP enrolment page (secret text + QR, shown once) and the
// recovery codes panel (shown once); both pages are history-encrypted and sent with no-store (R20).

import type { Relationship } from './accounts-pages';
import type { BookingMode } from './booking-pages';
import type { WorkDay } from './work-pages';

/** Where the page is: patient website, doctor console, admin panel. */
export type AuthSurface = 'patient_web' | 'console' | 'admin';

/** The second step a person uses (R6): the PIN, or an authenticator app code. */
export type SecondStepMethod = 'pin' | 'totp';

/**
 * One problem code from the server (lang/json/auth_errors: `auth_errors.<code>`), for the page's
 * own Alert. Field errors come through Inertia's `errors` as usual.
 */
export type AuthProblem = {
    code: string;
    /** Minutes left of a lock or a wait (pin_locked, too_many_attempts), when the server knows them. */
    minutes?: number | null;
    /** Tries left on the code (patient surface only, R3); never sent on console or admin. */
    triesLeft?: number | null;
};

/** WB-14 / DC-01 / AD-01: phone, then the 6-digit code (component `<surface>/auth/sign-in`). */
export type SignInPageProps = {
    surface: AuthSurface;
    step: 'phone' | 'code' | 'choose_account';
    /** The number the code went to, masked; null on the phone step. */
    phoneMasked: string | null;
    codeLength: 6;
    /** Seconds until "Resend code" may be pressed again (0 = now). */
    resendAfterSeconds: number;
    /** Many people ask for codes today, so one may not come; the same for every number (plan-WP-15 decision 6). */
    manyAskForCodes?: boolean;
    /** Code life in minutes (`otp.valid_minutes`), for the hint under the boxes. */
    codeValidMinutes: number;
    problem: AuthProblem | null;
    /** `/dev/messages` on a developer PC in sample mode; null on every other server. */
    devMessagesUrl: string | null;
    /** R24: a phone holding a staff AND a partner account picks one (admin surface only). */
    accounts: { kind: 'staff' | 'partner'; label: string }[] | null;
    /** A notice carried from the previous page ("You were signed out", a sign-out on another surface). */
    notice:
        | 'signed_out'
        | 'signed_out_idle'
        | 'signed_out_unsaved'
        | 'signed_out_other_surface'
        | 'freeze_done'
        | null;
    actions: {
        sendCode: string;
        verifyCode: string;
        /** Back to the phone step (clears the code state). */
        changeNumber: string;
        /** R24: POST { kind }. Null except on the choose_account step. */
        chooseAccount: string | null;
        /** Patient surface only (R1); null on console and admin. */
        forgotPin: string | null;
        /** The page for somebody whose old SIM is gone; null on console and admin. */
        lostNumber?: string | null;
    };
};

/** Patient sign-up WB-15: the two ticks (component `patient/auth/sign-up-consent`). */
export type ConsentDocument = {
    key: 'signup_required' | 'signup_optional';
    version: number;
    /** The language of this text: sent back as `shownLocale`, so the consent names the words that were read. */
    locale: 'bn' | 'en';
    required: boolean;
    title: string;
    /** Plain text paragraphs in the page language; carries the legal draft mark until AD-36 replaces it. */
    body: string[];
    isDraft: boolean;
};

export type SignUpConsentPageProps = {
    phoneMasked: string;
    documents: ConsentDocument[];
    problem: AuthProblem | null;
    /** POST { ticks: { signup_required: boolean, signup_optional: boolean }, versions: { [key]: number }, shownLocale: documents[0].locale } */
    actions: { submit: string; cancel: string };
};

/** Patient sign-up, details step (component `patient/auth/sign-up-details`). */
export type SignUpDetailsPageProps = {
    phoneMasked: string;
    /** Minimum age in years for an own account (`accounts.own_account_age`). */
    ownAccountAge: number;
    districts: { id: string; name: string }[];
    /** Upazilas of every district listed, filtered on the page by district id. */
    upazilas: { id: string; districtId: string; name: string }[];
    sexes: ('female' | 'male' | 'other')[];
    languages: ('bn' | 'en')[];
    pinLength: 6;
    /** `invite.enabled`: ask for the code of whoever invited them. */
    takesInvites: boolean;
    problem: AuthProblem | null;
    /**
     * POST { name, birth_date (DD/MM/YYYY as typed), sex, district_id, upazila_id, language, pin,
     * pin_confirmation, invite_code? }.
     */
    actions: { submit: string; back: string };
};

/** WB-16 / DC-01 / AD-01 second step (component `<surface>/auth/second-step`). */
export type SecondStepPageProps = {
    surface: AuthSurface;
    method: SecondStepMethod;
    /** Recovery codes exist (staff and doctors with TOTP only, open question 3). */
    recoveryAllowed: boolean;
    phoneMasked: string;
    problem: AuthProblem | null;
    /**
     * `ask_admin`: a staff or doctor account whose second step must be reset by an admin (R1, R7);
     * the form is hidden and the help text shows. `locked`: the PIN lock is on (problem.minutes).
     */
    state: 'ready' | 'locked' | 'ask_admin';
    /** POST { pin } or { code } or { recovery_code } */
    actions: { submit: string; forgotPin: string | null; cancel: string };
};

/** Gate: set a 6-digit PIN (component `console/auth/set-pin`, `admin/auth/set-pin`). */
export type SetPinPageProps = {
    surface: AuthSurface;
    pinLength: 6;
    problem: AuthProblem | null;
    /** POST { pin, pin_confirmation } */
    actions: { submit: string; cancel: string };
};

/** Gate: enrol the authenticator app (component `admin/auth/enrol`; also used on the security pages). */
export type TotpEnrolmentProps = {
    /** `data:image/svg+xml;base64,...` made on the server; shown in an <img> (R20: no innerHTML). */
    qrDataUri: string;
    /** The secret as text, grouped in 4s, for typing by hand. */
    secretText: string;
    issuer: string;
    accountLabel: string;
};

export type EnrolPageProps = {
    surface: AuthSurface;
    /** Null when the PIN method is chosen (the default, decision 15). */
    totp: TotpEnrolmentProps | null;
    problem: AuthProblem | null;
    /** POST { method: 'pin' } or { method: 'totp', code } */
    actions: { submit: string; cancel: string };
};

/** Patient forgot PIN (component `patient/auth/forgot-pin`): phone, code, new PIN twice. */
export type ForgotPinPageProps = {
    step: 'phone' | 'code' | 'new_pin' | 'done';
    phoneMasked: string | null;
    codeLength: 6;
    pinLength: 6;
    resendAfterSeconds: number;
    /** Many people ask for codes today, so one may not come; the same for every number (plan-WP-15 decision 6). */
    manyAskForCodes?: boolean;
    problem: AuthProblem | null;
    devMessagesUrl: string | null;
    actions: {
        sendCode: string;
        verifyCode: string;
        setPin: string;
        signIn: string;
        /** The page for somebody whose old SIM is gone. */
        lostNumber?: string | null;
    };
};

/** Re-consent at sign-in (FR-ACC-08, component `patient/auth/renew-consent`). */
export type RenewConsentPageProps = {
    documents: (ConsentDocument & {
        /** What changed since the version the person accepted, plain text. */
        changes: string[];
    })[];
    /** Shown when the required tick is declined (FL-43 step 4). */
    dataRightsUrl: string;
    /** AI listening was withdrawn alone and stays off (plan-WP-08 decision 24). Optional until groups C and E1 are joined. */
    aiListeningOff?: boolean;
    /** Pages without `consent-current`; `signOut` is a POST. Null at the sign-in gate: the person is still a guest there. */
    links?: { consentHistory: string; devices: string; signOut: string } | null;
    /** Each managed dependant whose consent is due, with its own page (decision 50); empty at the sign-in gate. */
    dependantsDue?: { personId: string; name: string; consentUrl: string }[];
    problem: AuthProblem | null;
    /** POST { ticks, versions, shownLocale }; declining the required tick signs the person out. */
    actions: { submit: string };
};

/** The freeze link page (R12, component `website/freeze`): confirm, then POST with CSRF. */
export type FreezePageProps = {
    state: 'confirm' | 'done' | 'invalid';
    actions: { confirm: string | null; home: string };
};

/** One row of the device list (FR-ACC-13). */
export type DeviceRow = {
    id: string;
    /** "Chrome on Windows", "Dorodi app on Android" (user agent family only). */
    name: string;
    app: 'web' | 'patient_app' | 'doctor_app';
    platform: 'web' | 'android' | 'ios';
    isThisDevice: boolean;
    /** R4: signed in now, or signed out but still trusted. */
    state: 'signed_in' | 'signed_out';
    /** ISO 8601 UTC; the page shows Dhaka time through the kit formatter (BR-12). */
    lastSeenAt: string;
    signedInAt: string;
    /** Masked to /24, for example "103.12.45.x"; null when unknown. */
    ipMasked: string | null;
};

/** The two-step panel on every security page. */
export type TwoStepStatus = {
    enabled: boolean;
    method: SecondStepMethod;
    /** False when any role the person holds is off the admin list (CR-05): "Required by your role". */
    mayDisable: boolean;
    /** Staff and doctors only. */
    totpAvailable: boolean;
    /** Recommended to ADM and FIN (C-17): the info banner. */
    totpRecommended: boolean;
    recoveryCodesLeft: number | null;
};

/** The open request to move the own account to another number, which its owner can stop (WP-08 decision 37). */
export type NumberMoveProps = {
    newPhoneLast3: string;
    /** UTC. */
    askedAt: string;
    /** POST: "This was not me". */
    objectUrl: string;
};

/** WB-27 security tab / DC-30 / staff security page (component `<surface>/settings/security`). */
export type SecurityPageProps = {
    surface: AuthSurface;
    phoneMasked: string;
    twoStep: TwoStepStatus;
    devices: DeviceRow[];
    /** Minutes a step-up stays fresh (`sessions.step_up_minutes`), for the dialog hint. */
    stepUpMinutes: number;
    /** Shown once after enrolment or regeneration, then gone (R20: history encrypted, no-store). */
    recoveryCodes: string[] | null;
    /** Present only while an authenticator enrolment is open. */
    totpEnrolment: TotpEnrolmentProps | null;
    /** The open phone move (both codes step, decision 38); null or absent when none is open. */
    phoneChange?: PhoneChangeProps | null;
    /** On the patient website only, while such a request is open; else null. */
    numberMove?: NumberMoveProps | null;
    problem: AuthProblem | null;
    actions: {
        /** The two-step and the phone: null for an applicant, who has the own devices and the own PIN here (WP-11). */
        disableTwoStep: string | null;
        enableTwoStep: string | null;
        /** Starts the fresh code for turning two-step on (FL-04). */
        enableTwoStepCode: string | null;
        changePin: string;
        /** DELETE `${revokeDevice}/{id}` is NOT built on the page: each row's URL is here by id. */
        revokeDevice: Record<string, string>;
        signOutOthers: string;
        startPhoneChange: string | null;
        /** Staff and doctors: start, confirm, regenerate; null on the patient surface. */
        totpStart: string | null;
        totpConfirm: string | null;
        recoveryCodes: string | null;
        /** Staff and doctors with TOTP: POST { method: 'pin', code } back to the PIN (decision 13). */
        switchToPin?: string | null;
        stepUp: string;
    };
};

/** Phone move confirm step (decision 38): both codes on one page (inside the security page dialog). */
export type PhoneChangeProps = {
    oldPhoneMasked: string;
    newPhoneMasked: string;
    codeLength: 6;
    problem: AuthProblem | null;
    /** POST { old_code, new_code } */
    actions: { confirm: string; cancel: string };
};

/** AD-03 admin home with the active role picker (component `admin/home`). */
export type AdminHomePageProps = {
    /** Emergency accesses nobody looked at in time (plan-WP-19 decision 23); null for who may not, and when there is none. */
    lateEmergencies: { count: number; url: string } | null;
    roles: { code: string; name: string }[];
    activeRole: string | null;
    /** POST { role } */
    actions: { setActiveRole: string };
    /** Null where the module that counts is not there. */
    work?: StaffHomeWork | null;
};

/** The numbers and the desk of the first page (AD-04, AD-05; plan-WP-24 decisions 4, 5 and 9). */
export type StaffHomeWork = {
    asOf: string;
    span: 'day' | 'month';
    /** YYYY-MM: the month the numbers speak of, for whoever sees only months. */
    month: string | null;
    tiles: StaffTile[];
    desk: StaffDeskLine[];
    /** For an administrator: POST {url}/{YYYY-MM-DD}/again */
    againUrl: string | null;
};

export type StaffTile = {
    /** Its words: staff_home.number.{key}.name and .what */
    key: string;
    unit: 'count' | 'taka' | 'seconds';
    state: 'shown' | 'empty' | 'small' | 'unread';
    value: number | null;
    /** The day or the month before; null when it was not counted or is too small to show. */
    before: number | null;
    url: string | null;
};

export type StaffDeskLine = {
    /** Its words: staff_home.desk.{key} */
    key: string;
    isUnread: boolean;
    count: number | null;
    hasMore: boolean;
    since: string | null;
    /** `since` is the date it was due, not since when it waits. */
    isDue: boolean;
    late: number;
    url: string | null;
};

/** The home of the console: the day of the doctor (component `console/home`, plan-WP-19 decision 1). */
export type ConsoleHomePageProps = {
    /** Null for a login that has no day of patients. */
    day: WorkDay | null;
};

/** One person the viewer may pick (PA-17, plan-WP-08 decisions 2 and 50). */
export type PickerPerson = {
    personId: string;
    name: string;
    /** The viewer, a dependant the viewer manages, or a person the viewer is caregiver for. */
    kind: 'self' | 'dependant' | 'cared_for';
    relationship: Relationship | null;
    /** A dependant whose consent is due (decision 50); false for everyone else. */
    consentNeeded: boolean;
    /** GET the consent page of that dependant; null unless consentNeeded. */
    consentUrl: string | null;
    /** POST: makes this person the picked one. */
    pickUrl: string;
};

/** The picker of the patient home page. */
export type HomePicker = {
    /** The viewer first, then the dependants they manage and the people they care for, by name. */
    people: PickerPerson[];
    /** The picked person, or the viewer's own person while nobody is picked. */
    currentId: string;
    /** GET the family page ("Add family member"); null hides the entry. */
    addUrl: string | null;
};

/** One part of the home of a patient. `isRead: false`: it could not be read (all of it), and the page says so. */
export type HomePart<T> = { isRead: boolean; data: T };

/** The instant consult of this person that runs, or that waits for its payment. */
export type HomeRunning = {
    bookingId: string;
    state: 'unpaid' | 'checked' | 'waiting' | 'assigned' | 'in_call';
    /** ISO 8601 UTC. `unpaid`: pay until then. `checked`: until then we say what became of the payment. */
    until: string | null;
    /** While waiting: how many stand before. */
    ahead: number | null;
    /** While waiting: null when no doctor is there who could take this patient. */
    waitMinutes: number | null;
    url: string;
    /** A page of its own, so a plain link: only its own answer allows the camera. */
    callUrl: string | null;
    /** Why this login has no way into a call that is open: a caregiver may book and not join. */
    callClosed: string | null;
};

/** One of the next consults. */
export type HomeConsult = {
    id: string;
    /** Title and name; null: the doctor is not with us any more. */
    doctor: string | null;
    /** ISO 8601 UTC, shown in Dhaka time. */
    startsAt: string;
    endsAt: string | null;
    /** The Dhaka day, when it has a word. */
    day: 'today' | 'tomorrow' | null;
    mode: BookingMode;
    state: 'unpaid' | 'checked' | 'coming' | 'open' | 'in_call' | 'doctor_out';
    until: string | null;
    /** From when the call can be joined; null when that is now, or never. */
    opensAt: string | null;
    /** The doctor was told nothing yet, and this login may write it. */
    needsForm: boolean;
    url: string;
    callUrl: string | null;
    /** Why this login has no way into a call that is open: a caregiver may book and not join. */
    callClosed: string | null;
};

export type HomeNext = {
    running: HomeRunning | null;
    /** Soonest first, three at most. */
    coming: HomeConsult[];
    hasMore: boolean;
    listUrl: string;
    /** How the open page asks again: `now` somebody waits or may come in, `day` a consult is today, null not at all. */
    watch: 'now' | 'day' | null;
};

export type HomeDoctor = {
    /** Null: a doctor now is not sold, or one runs for this person. */
    now: {
        state: 'open' | 'busy' | 'no_doctor' | 'closed';
        waitMinutes: number | null;
        opensAt: string | null;
        url: string;
    } | null;
    bookUrl: string;
    /** This person never had a consult here. */
    isNew: boolean;
};

/** One line of what waits for the person. */
export type HomeWait = {
    key:
        | 'dues'
        | 'chat_fee'
        | 'referrals'
        | 'follow_up'
        | 'invitation'
        | 'notice'
        | 'profile';
    count: number | null;
    taka: number | null;
    /** A day, or a moment in UTC. */
    at: string | null;
    title: string | null;
    url: string;
};

export type HomeWayKey =
    | 'records'
    | 'prescriptions'
    | 'family'
    | 'videos'
    | 'helper'
    | 'orders'
    | 'support';

/** The home of a patient (component `patient/home`, PA-15). */
export type PatientHomePageProps = {
    /** Null for an account without a person of its own. */
    picker?: HomePicker | null;
    /** The help page of this person, or the one of the website. */
    emergencyUrl: string;
    next: HomePart<HomeNext | null>;
    doctor: HomePart<HomeDoctor | null>;
    waits: HomePart<HomeWait[] | null>;
    ways: HomePart<Partial<Record<HomeWayKey, string>> | null>;
};

/** AD-61 message log, developer PC only (component `dev/messages`). */
export type MessageLogRow = {
    id: string;
    channel: 'sms' | 'email';
    toMasked: string;
    /** `otp.sign_in`, `security.new_sign_in`, ... */
    purpose: string;
    /** ISO 8601 UTC, shown in Dhaka time. */
    sentAt: string;
    /** The message text with the code: shown ONLY on this dev page. */
    body: string;
};

export type MessageLogPageProps = {
    rows: MessageLogRow[];
    /** The exact phone filter as typed back (`filter[phone]`), or null. */
    phoneFilter: string | null;
    actions: { search: string };
};

/** Session timeout dialog data (AD-02 / DC-32), shared on staff and patient work pages. */
export type SessionTimeoutProps = {
    idleMinutes: number;
    /** UI constant: warn 2 minutes before the end (decision 27). */
    warnBeforeSeconds: 120;
    keepaliveUrl: string;
    signOutUrl: string;
};
