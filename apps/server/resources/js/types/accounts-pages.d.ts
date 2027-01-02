// The props contract of every WP-08 patient and website page (plan-WP-08 step 1, written by the lead).
// Group E builds the pages against it with stub props; groups A to D's controllers send exactly these
// keys (a Pest test renders each Inertia page and checks the component name and the prop keys, step 4;
// tests/Support/AccountsPagesContract.php is the reader). The WP-08 admin pages are in admin-pages.d.ts.
// Rules every type below follows:
// - Every URL a page posts to or opens arrives as a prop (`actions`, `url`): the pages never build a URL.
// - Ids are strings (public uuids). Every time is an ISO 8601 string from the server, shown in Dhaka
//   time by the kit (DD/MM/YYYY); a date without a time is `YYYY-MM-DD`. No money on these pages.
// - Phones reach the browser masked (`*******678`), except the number the person is typing right now.
// - Who may see which profile field is decision 48: a field group the viewer's basis and scopes do not
//   allow is ABSENT (an optional `?` key, never a null). Each such key says in its comment who gets it.
// - A save sends back the version it was given (decision 8): `version` (the person's row version, or
//   the set version of the sharing page). A stale save answers 409 `stale_write` and the page is
//   visited again with fresh props (no form code needed).
// - A page with an action on the step-up list (decision 46) has `stepUp` (the dialog) and `problem`
//   (step_up_required, cooloff_active from auth_errors, shown once).
// ASSUMPTION (accepted 22 Dec): an Accounts refusal on a page (accounts_errors codes such as family_full or
// field_not_allowed) comes back through Inertia's shared `errors`, so no page has a prop for it.
// ASSUMPTION: the acting-for bar and the person picker (spec/06 section 0, PA-17, WB-17) read the picked person from
// one shared prop of the patient surface, added in step 4 through a Core contract that Accounts binds (as
// AdminSurfacePrompts is) and named in SharedPropsTest: `{ personId, name }` of the picked person when it is not the
// viewer's own, else null, checked through PersonAccess on every request (decision 2: the session key never decides
// access), not from these page props.
// Component names are the keys of AccountsPageComponents at the end of this file.
import type { Paginated } from '@/kit/data/list-query';
import type {
    AuthProblem,
    ConsentDocument,
    SecondStepMethod,
} from '@/types/auth-pages';

// ---------------------------------------------------------------- Shared shapes

/** The step-up dialog of a page with an action on the step-up list (decision 46; kit StepUpDialog). */
export type AccountStepUp = {
    /** POST { pin } or { code }: WP-07's step-up route. */
    url: string;
    method: SecondStepMethod;
    /** `sessions.step_up_minutes`, for the dialog hint. */
    minutes: number;
};

export type AccountTabKey =
    | 'profile'
    | 'family'
    | 'caregivers'
    | 'sharing'
    | 'access_log'
    | 'consents'
    | 'data_rights'
    | 'preferences'
    | 'security';

/**
 * One tab of the Account area (WB-27 becomes tabs, each tab a page; Routes). ASSUMPTION (accepted 22 Dec): the server
 * sends the tabs, because two of them name the viewer's own person and the access log needs its key.
 */
export type AccountTab = {
    key: AccountTabKey;
    href: string;
};

/** A person named on a page: display name only (decision 45 labels). */
export type PersonRef = {
    personId: string;
    name: string;
};

export type Sex = 'female' | 'male' | 'other' | 'unknown';

export type BloodGroup =
    | 'A+'
    | 'A-'
    | 'B+'
    | 'B-'
    | 'AB+'
    | 'AB-'
    | 'O+'
    | 'O-';

/** Decision 13. */
export type Relationship =
    | 'son'
    | 'daughter'
    | 'father'
    | 'mother'
    | 'grandparent'
    | 'grandchild'
    | 'spouse'
    | 'sibling'
    | 'other';

export type MemberRole = 'holder' | 'adult' | 'dependant';

/** What a family adult may share with another adult of a common group (decision 17). */
export type FamilyShareScope =
    | 'profile'
    | 'bookings'
    | 'consults'
    | 'prescriptions'
    | 'vault_all'
    | 'payments';

/** The ticks of a caregiver link (decision 21); `profile` comes with every link and is never a tick. */
export type CaregiverScope =
    | 'bookings'
    | 'consults'
    | 'consult_on_behalf'
    | 'prescriptions'
    | 'vault_all'
    | 'payments'
    | 'act_for'
    | 'recordings';

/** The profile fields a viewer may edit (decision 48; PersonAccess::FIELDS_EDIT). */
export type ProfileField =
    | 'display_name'
    | 'birth_date'
    | 'sex'
    | 'preferred_language'
    | 'upazila_id'
    | 'blood_group'
    | 'allergies'
    | 'conditions'
    | 'nid'
    | 'address';

/** The allowed values of `accounts.profile_required_fields` (decision 6): what the missing list names. */
export type RequiredProfileField =
    | 'name'
    | 'birth_date'
    | 'sex'
    | 'area'
    | 'blood_group'
    | 'preferred_language';

/**
 * Every upazila, in coverage or not (decision 5, AreaTree): coverage is a booking question, so no
 * coverage flag. ASSUMPTION (accepted 22 Dec): the same two lists as WP-07's sign-up details page, filtered on the page
 * by district.
 */
export type AreaChoices = {
    districts: { id: string; name: string }[];
    upazilas: { id: string; districtId: string; name: string }[];
};

/** One allergy (decision 9). A doctor or import row is read-only here ("Ask for a correction"). */
export type AllergyRow = {
    id: string;
    substance: string;
    genericName: string | null;
    reaction: string | null;
    severity: 'mild' | 'moderate' | 'severe' | 'unknown';
    source: 'patient' | 'doctor' | 'import';
    /** PUT { substance, generic_name, reaction, severity }; null for a doctor or import row or without manage scope. */
    updateUrl: string | null;
    /** DELETE; null as updateUrl. */
    removeUrl: string | null;
};

/** One condition (decision 9). */
export type ConditionRow = {
    id: string;
    condition: string;
    onsetDate: string | null;
    status: 'active' | 'resolved' | 'unknown';
    source: 'patient' | 'doctor' | 'import';
    /** PUT { condition, onset_date, status }; null as AllergyRow.updateUrl. */
    updateUrl: string | null;
    removeUrl: string | null;
};

/** The viewer's own profile: own reads every field group (decision 48), so every key is present. */
export type OwnProfile = {
    personId: string;
    name: string;
    age: number;
    sex: Sex;
    birthDate: string;
    preferredLanguage: 'bn' | 'en';
    upazilaId: string | null;
    bloodGroup: BloodGroup | null;
    allergies: AllergyRow[];
    conditions: ConditionRow[];
    /** Masked to the last 4 digits until "show" (decision 7); null when none is saved. */
    nidMasked: string | null;
    address: string | null;
    completenessPct: number;
    missingFields: RequiredProfileField[];
};

/**
 * A person as one reader may see them (decision 48, PersonResource): the display identity always, every
 * other group only for the readers named on it. A family manager receives every key.
 */
export type PersonView = {
    personId: string;
    /** Display identity (`profile`): own, family_manager, a caregiver, a share with `profile`. */
    name: string;
    age: number;
    sex: Sex;
    /** own and family_manager only (the lost-SIM check and the own-account offer read it). */
    birthDate?: string;
    /** own and family_manager; a caregiver with `act_for`. Never under a share. */
    preferredLanguage?: 'bn' | 'en';
    upazilaId?: string | null;
    /** own and family_manager; a caregiver or a share under `prescriptions` or `consults`. */
    bloodGroup?: BloodGroup | null;
    allergies?: AllergyRow[];
    conditions?: ConditionRow[];
    /** own and family_manager only, masked to the last 4 digits until "show" (decision 7). */
    nidMasked?: string | null;
    address?: string | null;
    /** own and family_manager only. */
    completenessPct?: number;
    missingFields?: RequiredProfileField[];
};

/** A consent text to read and tick on an Accounts page (the frozen published version). */
export type AccountConsentText = {
    key:
        | 'signup_required'
        | 'signup_optional'
        | 'family_membership'
        | 'caregiver_link'
        | 'dependant_permission'
        /** For one order at a pharmacy (WP-22b). */
        | 'pharmacy_send';
    version: number;
    /** The language of this text (as ConsentDocument). */
    locale: 'bn' | 'en';
    required: boolean;
    title: string;
    /** Plain text paragraphs in the page language; carries the legal draft mark until AD-36 replaces it. */
    body: string[];
    isDraft: boolean;
};

/** An invitation the viewer sent that waits (decision 14): the masked number and "waiting". */
export type SentInvitationRow = {
    invitationId: string;
    /** The last 3 digits only (`account_invitations.phone_last3`). */
    phoneMasked: string;
    relationship: Relationship | null;
    sentAt: string;
    expiresAt: string;
    /** DELETE (the inviter cancels). */
    cancelUrl: string;
};

export type ConsentPurpose =
    | 'terms'
    | 'privacy'
    | 'recording'
    | 'ai_listening'
    | 'improvement'
    | 'offers'
    | 'consult'
    | 'sharing'
    | 'consult_form';

/** `consent_records.context` (decision 27 adds family and dependant). */
export type ConsentContext =
    | 'signup'
    | 'reconsent'
    | 'consult'
    | 'pharmacy_send'
    | 'referral'
    | 'bionic_link'
    | 'caregiver_link'
    | 'settings'
    | 'doctor_onboarding'
    | 'call_invite'
    | 'family'
    | 'dependant';

export type DataRequestType = 'export' | 'correction' | 'deletion';

export type DataRequestStatus =
    | 'received'
    | 'in_progress'
    | 'waiting_patient'
    | 'switched_off'
    | 'done'
    | 'refused'
    | 'cancelled';

// ---------------------------------------------------------------- Profile (group A)

/** PA-84 Me + PA-85 Edit profile (WB-27 profile tab): GET /app/account, the viewer's own person. */
export type ProfilePageProps = {
    tabs: AccountTab[];
    person: OwnProfile;
    /** The person's row version (decision 8), sent back as `version`. */
    version: string;
    editable: ProfileField[];
    areas: AreaChoices;
    /** The enabled languages (`lang.*`). */
    languages: ('bn' | 'en')[];
    /** `accounts.own_account_age`: an own birth date younger than this is refused (decision 5). */
    ownAccountAge: number;
    stepUp: AccountStepUp;
    problem: AuthProblem | null;
    actions: {
        /** PUT { name, birth_date, sex, upazila_id, preferred_language, blood_group, version }. */
        saveProfile: string;
        /**
         * PUT { nid, address, remove_nid }: step-up and cool-off (decision 7). An empty `nid` leaves the saved number;
         * `remove_nid: true` removes it, and is refused (error `nid`) beside a typed number.
         */
        saveIdentity: string;
        /** GET JSON { nid }: the whole NID once ("show"); null when none is saved. */
        showNid: string | null;
        /** POST { substance, generic_name, reaction, severity }. */
        addAllergy: string;
        /** POST { condition, onset_date, status }. */
        addCondition: string;
        /** The number change lives on the security page (PA-98, WP-07). */
        changePhone: string;
    };
};

/**
 * PA-86 open member, PA-85 for another person: GET /app/people/{person} (ASSUMPTION (accepted 22 Dec): the plan names
 * only the PUT twin; one page for a dependant or adult of a common group and a person the viewer cares for).
 * `{person}` is bound under Scope::Profile: a viewer whose share or link gives no `profile` scope (only
 * `prescriptions`, say) does not get this page (404).
 */
export type FamilyMemberPageProps = {
    person: PersonView;
    /** The other adults of the family, named beside the declaration and sent back with it as `seen_by`. */
    seenBy: FamilyName[];
    /** The member row in a group shared with the viewer; null for a person the viewer only cares for. */
    membership: {
        groupId: string;
        groupName: string;
        role: MemberRole;
        /** The word of the viewer, who invited or added this person; null for everybody else. */
        relationship: Relationship | null;
        joinedAt: string;
    } | null;
    /** The person's row version (decision 8); null when the viewer may edit nothing. */
    version: string | null;
    /** Empty for a reader who may only read; the two act_for fields for a caregiver with `act_for`. */
    editable: ProfileField[];
    /** Null when the viewer may not edit the upazila. */
    areas: AreaChoices | null;
    languages: ('bn' | 'en')[];
    /**
     * The `dependant_permission` declaration (decision 13), for a birth date that makes a dependant an adult; null for a
     * viewer who may not change the birth date.
     */
    declaration: AccountConsentText | null;
    stepUp: AccountStepUp;
    problem: AuthProblem | null;
    actions: {
        /**
         * PUT { the editable fields, version, declaration, versions }; null when nothing is editable. `declaration: true`
         * and `versions: { dependant_permission: declaration.version }` are asked for (error `declaration`, then
         * `versions`) only when the new birth date reaches the own-account age and it was not declared before.
         */
        saveProfile: string | null;
        /** PUT { nid, address, remove_nid } (as ProfilePageProps): own and family_manager only, step-up and cool-off. */
        saveIdentity: string | null;
        /** GET JSON { nid }: writes an access log row (decision 7); family_manager only. */
        showNid: string | null;
        /** POST; family_manager only. */
        addAllergy: string | null;
        addCondition: string | null;
        /** GET the health records, where the viewer may read them (`vault_all`); null otherwise. Always sent. */
        vault?: string | null;
        /** GET PA-91 for this person (manage scope). */
        sharing: string | null;
        /** GET PA-96 for this person (manage scope). */
        consents: string | null;
        /** GET PA-92: a dependant at the own-account age, for a managing adult. */
        ownAccount: string | null;
        /** GET PA-97 with `?person={uuid}`, so the page starts on this person; for a manager only. */
        corrections: string | null;
        back: string;
    };
};

/** Somebody of a family by the row there (Support\FamilySight): a page sends back the ids of the names it showed. */
export type FamilyName = { id: string; name: string };

/** PA-93 language, digits, large text, low data (WB-27): GET /app/account/preferences (ASSUMPTION (accepted 22 Dec): the plan names only the PUT). */
export type PreferencesPageProps = {
    tabs: AccountTab[];
    // The current values are the shared `prefs` (UiPreferences); this page only saves them (decision 10).
    actions: {
        /** PUT { locale, digits, large_text, low_data_mode }. */
        save: string;
    };
};

// ---------------------------------------------------------------- Family (group A)

/** One member of a group, as the family page lists them (names only, no record of another adult, RL-04). */
export type FamilyMemberRow = {
    memberId: string;
    personId: string;
    name: string;
    role: MemberRole;
    /** The word of the viewer, who invited or added this person; null for everybody else. */
    relationship: Relationship | null;
    joinedAt: string;
    isMe: boolean;
    /**
     * The person is switched off (CR-28): the row stays with the name and "Not in use now", without a link and without a
     * reason. Always sent; optional until the page shows it (F4).
     */
    notInUse?: boolean;
    /**
     * A switched-off dependant, for a viewer who manages them: POST `url` keeps the record (no step-up), "Can be kept
     * until {until}". Null otherwise. Always sent; optional until the page shows it (F4).
     */
    keep?: { url: string; until: string } | null;
    /**
     * A dependant whose consent is due (decision 50): the "Consent needed for {name}" badge. False for a viewer who
     * does not manage this dependant.
     */
    consentNeeded: boolean;
    /**
     * A dependant who reached the own-account age (decision 38): the "Move to own account" entry. False for a viewer
     * who does not manage this dependant.
     */
    ownAccountOffered: boolean;
    /** GET the member page; null for another adult who gives the viewer no `profile` scope (that page answers 404). */
    url: string | null;
    /**
     * GET the health records of this person, where the viewer may read them (`vault_all`): also when that is all they were
     * given and `url` is null. Always sent.
     */
    vaultUrl?: string | null;
    /** GET the consent page of a dependant whose consent is due; null otherwise, and for a viewer who does not manage them. */
    consentUrl: string | null;
    /**
     * DELETE: the holder removes an adult, a manager removes a dependant (step-up and cool-off); null otherwise. For a
     * dependant { reason } may say why, one of 'added_by_mistake' | 'no_longer_managed' | 'other' (words:
     * `accounts.removal_reason.*`), never typed text.
     */
    removeUrl: string | null;
    /** POST { member_id }: the holder hands the holder role to this adult (step-up and cool-off); null otherwise. */
    makeHolderUrl: string | null;
};

/** A dependant removed inside the restore window (decision 49): managers only. */
export type RemovedDependantRow = {
    personId: string;
    name: string;
    removedAt: string;
    /** The last day a restore is possible. */
    restoreUntil: string;
    /** POST; a full group answers 409 family_full. */
    restoreUrl: string;
};

/** One family group the viewer is an active holder or adult of (an adult may be in several, RT-30). */
export type FamilyGroupView = {
    groupId: string;
    name: string;
    viewerRole: 'holder' | 'adult';
    canManageDependants: boolean;
    /** `max_members_snapshot`; the count is active members plus pending family invitations (decision 12). */
    maxMembers: number;
    memberCount: number;
    members: FamilyMemberRow[];
    /** The holder's pending family invitations; empty for other adults. */
    pendingInvitations: SentInvitationRow[];
    /** Managers only; empty for others. */
    removed: RemovedDependantRow[];
    /** P state: the viewer is the last adult and dependants remain, so leaving is refused with this reason. */
    lastAdultWithDependants: boolean;
    actions: {
        /** DELETE the viewer's own member row (leave); null when lastAdultWithDependants. */
        leave: string | null;
        /** GET PA-87 for this group; null when full or without manage right. */
        addDependant: string | null;
        /** GET PA-88 for this group; holder only, null when full. */
        inviteAdult: string | null;
    };
};

/** PA-86 Family group (WB-27 family tab): GET /app/family. */
export type FamilyPageProps = {
    tabs: AccountTab[];
    /** Empty before the first group: the first add or invite creates one (decision 11). */
    groups: FamilyGroupView[];
    stepUp: AccountStepUp;
    problem: AuthProblem | null;
    actions: {
        /** POST { name }: create a group (409 already_holds_family when the viewer holds one). */
        create: string;
        /** GET PA-87 without a group; null when the viewer holds a group (the group's own link is used). */
        addDependant: string | null;
        /** GET PA-88 without a group; null when the viewer holds a group. */
        inviteAdult: string | null;
        /** GET PA-89. */
        invitations: string;
    };
};

/**
 * PA-87 Add dependant: GET /app/family/{group}/dependants/new for a group the viewer holds or manages, and
 * GET /app/family/dependants/new when the viewer holds no group (ASSUMPTION: the plan names only
 * POST /app/family/{group}/dependants; the no-group submit is POST /app/family/dependants, which creates the group
 * and adds the dependant in one transaction, decision 11).
 */
export type AddDependantPageProps = {
    /** The group the dependant joins; null when the viewer holds none yet (the add creates it, decision 11). */
    group: PersonGroupRef | null;
    /** At or over this age the declaration is required (decision 13); under it the child rules apply. */
    ownAccountAge: number;
    areas: AreaChoices;
    languages: ('bn' | 'en')[];
    /** The two sign-up texts the adult ticks for the dependant (decision 13). */
    documents: ConsentDocument[];
    /** The `dependant_permission` declaration for an adult dependant (decision 26). */
    declaration: AccountConsentText;
    /** The other adults of the group, named beside the declaration and sent back with it as `seen_by`. */
    seenBy: FamilyName[];
    actions: {
        /**
         * POST { name, birth_date, sex, upazila_id, preferred_language, blood_group, relationship, ticks,
         * versions, declaration }: the group's add route, or the first-group path when `group` is null.
         */
        submit: string;
        back: string;
    };
};

/** A group named on a form. */
export type PersonGroupRef = {
    groupId: string;
    name: string;
};

/** PA-88 Invite a family adult: GET /app/family/invite (ASSUMPTION (accepted 22 Dec): the plan names only the POST and DELETE). */
export type InviteAdultPageProps = {
    /** The viewer's held group; null when none yet (the invitation creates it, decision 11). */
    group: PersonGroupRef | null;
    /** The dependants at or over the own-account age: the new adult will see them, so they must have agreed. */
    grownDependants: FamilyName[];
    pending: SentInvitationRow[];
    /**
     * The 6-digit code of the invitation just sent, to pass on by voice (decision 14); null otherwise.
     * ASSUMPTION: shown once, from a one-time session flash, on the page the send redirects to; that page is rendered
     * with Inertia::encryptHistory() (as AuthPages::render does; the app turns no history encryption on by default),
     * so sign-out's clearHistory() makes it unreadable; never in a URL, a log or a shared prop.
     */
    issuedCode: string | null;
    stepUp: AccountStepUp;
    problem: AuthProblem | null;
    actions: {
        /** POST { phone, confirmed: true, relationship, agreed, dependants: the ids of `grownDependants` }: step-up and cool-off. */
        submit: string;
        back: string;
    };
};

/**
 * One invitation to the viewer's own number (decision 14). Until it is accepted the card shows only
 * its kind, never the inviter or the person concerned. ASSUMPTION (accepted 22 Dec): the accept sends the code and the
 * ticks in one POST (the plan has no separate code check route).
 */
export type ReceivedInvitationRow = {
    invitationId: string;
    kind: 'family_adult' | 'caregiver' | 'own_account';
    expiresAt: string;
    /** own_account while the other managers may object (`accounts.own_account_wait_days`); null: it can be accepted now. */
    acceptFrom: string | null;
    /** 6 for family_adult and caregiver (the code passed by voice); null for own_account (decision 38). */
    codeLength: 6 | null;
    /** family_membership (family_adult); the two sign-up texts (own_account); none for caregiver. */
    documents: AccountConsentText[];
    /** caregiver: "Accepting turns on two-step sign-in for your account" (decision 4). */
    turnsOnTwoStep: boolean;
    /** POST { code, ticks, versions, shownLocale } (shownLocale only with `documents`); own_account: code null. */
    acceptUrl: string;
    /** POST. */
    declineUrl: string;
};

/** PA-89 Accept invitation: GET /app/invitations (only invitations whose phone is the viewer's). */
export type InvitationsPageProps = {
    invitations: ReceivedInvitationRow[];
    /** After an own-account move: the offer to stay in the family as an adult, while it is open (GET own-account-stay). */
    stay: { familyName: string; until: string; url: string } | null;
    actions: {
        /** GET PA-86, the page that links here. */
        back: string;
    };
};

/** PA-92 Move to own account: GET /app/people/{person}/own-account (a managing adult; the dependant at the age). */
export type OwnAccountPageProps = {
    person: PersonRef;
    ownAccountAge: number;
    /** The days a move started now waits before it can be accepted; 0 when nobody else manages the dependant. */
    waitDays: number;
    /** The one pending move of this dependant (decision 14); null when none. */
    pending: {
        invitationId: string;
        phoneMasked: string;
        startedBy: string;
        startedAt: string;
        /** null: it can be accepted at once. */
        acceptFrom: string | null;
        expiresAt: string;
        /** DELETE: any managing adult may cancel it. */
        cancelUrl: string;
    } | null;
    stepUp: AccountStepUp;
    problem: AuthProblem | null;
    actions: {
        /** POST { phone, confirmed: true }: step-up and cool-off; null while a move is pending. */
        start: string | null;
        /** "Keep as is for now" goes back (the 30-day re-offer is a UI constant, decision 38). */
        back: string;
    };
};

/** After the accept of PA-92: GET /app/family/stay (the young person, while the offer is open). */
export type OwnAccountStayPageProps = {
    familyName: string;
    /** The last moment to choose. */
    until: string;
    /** family_membership. */
    documents: AccountConsentText[];
    actions: {
        /** POST { ticks, versions, shownLocale }; it leads to the sharing page. */
        stay: string;
        /** GET PA-86, "Not now". */
        back: string;
    };
};

// ---------------------------------------------------------------- Caregivers (group A)

/** A link on a person the viewer manages (the managing side). */
export type CaregiverLinkRow = {
    linkId: string;
    person: PersonRef;
    caregiverName: string;
    /** The caregiver is switched off (CR-28): the name with "Not in use now"; only the end action. Always sent; optional until F4. */
    notInUse?: boolean;
    scopes: CaregiverScope[];
    /** The caregiver may book, but this link was agreed to before the text named the form and the recording: say why they are closed. */
    formClosed: boolean;
    validUntil: string | null;
    acceptedAt: string;
    /** GET PA-90 to change it. */
    url: string;
    /** DELETE: ends at once, no step-up (decision 22). */
    removeUrl: string;
};

/** A caregiver invitation the viewer sent that waits. */
export type SentCaregiverInvitationRow = {
    invitationId: string;
    person: PersonRef;
    phoneMasked: string;
    scopes: CaregiverScope[];
    linkValidUntil: string | null;
    expiresAt: string;
    /** DELETE. */
    cancelUrl: string;
};

/** A person the viewer is caregiver for. */
export type CaredForRow = {
    linkId: string;
    person: PersonRef;
    scopes: CaregiverScope[];
    /** The caregiver may book, but this link was agreed to before the text named the form and the recording: say why they are closed. */
    formClosed: boolean;
    validUntil: string | null;
    /** GET the person page (FamilyMemberPageProps): display identity and what the scopes allow. */
    personUrl: string;
    /** DELETE: the caregiver may end the link (decision 22). */
    removeUrl: string;
};

/**
 * A link to somebody who was removed from their family (decisions 22 and 49): shown as the relation and "no longer in the
 * family", with the end action only. No name, no link to the person, nothing of the record.
 */
export type FormerCaredForRow = {
    linkId: string;
    relationship: Relationship | null;
    /** DELETE: the caregiver may end the link, so that a restore finds none. */
    removeUrl: string;
};

/**
 * A link to somebody who is switched off now (CR-28): the name with "Not in use now" and the end action. No link to the
 * person, nothing of what was shared and no reason.
 */
export type NotInUseCaredForRow = {
    linkId: string;
    name: string;
    /** DELETE: the caregiver may end the link. */
    removeUrl: string;
};

/** PA-90 Caregivers (WB-27): GET /app/caregivers (links I gave, people I care for). */
export type CaregiversPageProps = {
    tabs: AccountTab[];
    given: CaregiverLinkRow[];
    pending: SentCaregiverInvitationRow[];
    caringFor: CaredForRow[];
    /** Always sent; optional until the page shows it (F4). */
    notInUseCaringFor?: NotInUseCaredForRow[];
    formerCaringFor: FormerCaredForRow[];
    /** The own person and the dependants the viewer manages, each with its "Link a caregiver" page. */
    people: (PersonRef & { inviteUrl: string })[];
};

/**
 * PA-90 link a caregiver or change a link: GET /app/people/{person}/caregivers/new and
 * GET /app/caregiver-links/{link} (ASSUMPTION (accepted 22 Dec): the plan names only the POST, PUT and DELETE).
 */
export type CaregiverLinkPageProps = {
    person: PersonRef;
    /** The link being changed; null on the invite form. */
    link: {
        linkId: string;
        caregiverName: string;
        scopes: CaregiverScope[];
        /** This link was agreed to before the text named the form and the recording: with the tick for booking the page says why they stay closed. */
        formClosed: boolean;
        validUntil: string | null;
        acceptedAt: string;
    } | null;
    /** The ticks offered (decision 21): `recordings` only while `caregiver.may_share_recordings` is on. */
    scopesOffered: CaregiverScope[];
    /** `caregiver.link_end_presets_days`; "No end date" is always offered too. */
    endPresetsDays: number[];
    /** The `caregiver_link` text the patient agrees to on the invite form; null when changing a link. */
    document: AccountConsentText | null;
    /** The 6-digit code of the invitation just sent (as InviteAdultPageProps.issuedCode); null otherwise. */
    issuedCode: string | null;
    stepUp: AccountStepUp;
    problem: AuthProblem | null;
    actions: {
        /**
         * Invite: POST { phone, confirmed: true, scopes, end_preset_days, versions } (step-up and cool-off). `versions`
         * is required: { caregiver_link: document.version }, the text the form showed.
         * Change: PUT { scopes, end_preset_days } (step-up only when widening, checked in the Action).
         */
        submit: string;
        /** DELETE the link; null on the invite form. */
        remove: string | null;
        back: string;
    };
};

// ---------------------------------------------------------------- Sharing and access log (group B)

/** One adult of a common group and what the person shares with them (decision 17). */
export type ShareGranteeRow = {
    userId: string;
    name: string;
    /**
     * The adult is switched off (CR-28): the row stays while they hold a share, with "Not in use now". A save must send
     * what they hold, or it ends; nothing new can be given. Always sent.
     */
    notInUse?: boolean;
    scopes: FamilyShareScope[];
};

/** A caregiver's grants, shown here but changed only through the link (decision 22). */
export type ShareCaregiverRow = {
    linkId: string;
    name: string;
    /** The caregiver is switched off (CR-28): the name with "Not in use now"; `url` is the list, to remove the link. Always sent. */
    notInUse?: boolean;
    scopes: CaregiverScope[];
    validUntil: string | null;
    url: string;
};

/**
 * One hidden item (decision 18). The item's own screen hides it; this page lists it and shows it again.
 * ASSUMPTION (accepted 22 Dec): no item title until the module that owns the item type adds one.
 */
export type HiddenItemRow = {
    ruleId: string;
    itemType: 'vault_item' | 'prescription' | 'consult' | 'observation';
    itemId: string;
    /**
     * The one adult this rule hides it from (`hidden_from_user_id`; one rule names one adult): `id` is the user id,
     * `name` the display name (PatientDisplayNames, decision 45). Null = everyone but the person and their family
     * managers.
     */
    hiddenFrom: { id: string; name: string } | null;
    hiddenAt: string;
    /** DELETE ("Show again"): step-up and cool-off (decision 46), because more people see the item afterwards. */
    unhideUrl: string;
};

/** PA-91 Privacy and sharing: GET /app/people/{person}/sharing (manage scope). */
export type SharingPageProps = {
    tabs: AccountTab[];
    person: PersonRef;
    /** The set version over the live grant ids (decision 8), sent back as `version`. */
    version: string;
    grantees: ShareGranteeRow[];
    caregivers: ShareCaregiverRow[];
    hidden: HiddenItemRow[];
    stepUp: AccountStepUp;
    problem: AuthProblem | null;
    actions: {
        /** PUT { grants: { [userId]: scope[] }, version }: step-up only when widening (decision 46). */
        save: string;
        back: string;
    };
};

/** One opening of a record by someone else (decision 20); the person's own reads are left out. */
export type AccessLogRow = {
    id: string;
    occurredAt: string;
    person: PersonRef;
    /** Display label of who opened it (decision 45; null when nobody names the account: show the role alone), and the role code they acted in. */
    viewerLabel: string | null;
    viewerRole: string;
    basis:
        | 'acting_for'
        | 'consult'
        | 'share'
        | 'emergency'
        | 'partner_order'
        | 'staff_permission';
    /** An emergency opening: when it was reviewed (WP-19 fills it); null until then and for other bases. */
    reviewedAt: string | null;
};

/** PA-91 tab "Who opened my record": GET /app/account/access-log (own person and managed dependants). */
export type AccessLogPageProps = {
    tabs: AccountTab[];
    /** The own person and each dependant managed: the `filter[person]` choices. */
    people: PersonRef[];
    filters: { person: string | null };
    entries: Paginated<AccessLogRow>;
};

// ---------------------------------------------------------------- Consent (group C)

/** One consent row of a person (decision 28), newest first. */
export type ConsentHistoryRow = {
    id: string;
    documentKey: string;
    version: number;
    locale: 'bn' | 'en';
    /** The purposes of the text, listed one by one. */
    purposes: ConsentPurpose[];
    /** A row about one purpose (the AI listening switch) names it; null for a whole-text row. */
    purpose: ConsentPurpose | null;
    /** `not_given`: a no by somebody who had never given this text; `withdrawn`: a no after a yes. */
    action: 'given' | 'withdrawn' | 'not_given';
    method:
        | 'in_app_tick'
        | 'caregiver_on_behalf'
        | 'doctor_verbal'
        | 'patient_otp';
    context: ConsentContext;
    /** Who gave it: the person, a guardian (family manager) or a caregiver, with the display name. */
    givenBy: { kind: 'self' | 'guardian' | 'caregiver'; name: string };
    recordedAt: string;
    /**
     * "Read the text": the frozen published text. ASSUMPTION (accepted 22 Dec): the plan names no route for it.
     * GET JSON { title: string, body: string[] }: the body as paragraphs, like ConsentDocument.
     */
    textUrl: string;
};

/** PA-96 Consent history: GET /app/people/{person}/consents (manage scope). */
export type ConsentsPageProps = {
    tabs: AccountTab[];
    person: PersonRef;
    /** The own person and each dependant managed, each with its own consent page. */
    people: (PersonRef & { url: string })[];
    records: Paginated<ConsentHistoryRow>;
    /**
     * AiListeningStatus::allowed for the person (decision 24): false also while the required consent is not current. PUT
     * { enabled: true } answers 409 consent_required_for_person (field `enabled`) then; turning it off is always open.
     */
    aiListening: boolean;
    /** The person's latest whole-text row on each sign-up tick is `given`. */
    requiredGiven: boolean;
    optionalGiven: boolean;
    /** The person has never given this sign-up tick, in any version: it reads "not given", not "withdrawn". */
    neverGiven: { required: boolean; optional: boolean };
    stepUp: AccountStepUp;
    problem: AuthProblem | null;
    actions: {
        /** PUT { enabled }: no step-up either way (CR-07). */
        aiListening: string;
        /** POST: tick 2, no step-up; null when already withdrawn. */
        withdrawOptional: string | null;
        /** POST: tick 1, step-up and cool-off, opens the deletion request (decision 24); null when withdrawn. */
        withdrawRequired: string | null;
        /** GET: give the required consent again (own: the renew page; a dependant: decision 50); null while it is given. */
        agree: string | null;
        /** GET: the optional text, to give it (back); null while it is given, and while the required consent is not current. */
        agreeOptional: string | null;
        /** GET PA-97. */
        dataRights: string;
    };
};

/**
 * Consent for one person (manage scope), one component for two pages:
 * - GET /app/people/{person}/consents/renew (decision 50): the texts due for a dependant;
 * - GET /app/people/{person}/consents/optional (`actions.agreeOptional`): the optional text alone, for the own person or a
 *   dependant. `documents` then has no required text, so there is no required tick; the tick of the text is still needed.
 */
export type ConsentRenewPersonPageProps = {
    person: PersonRef;
    /**
     * True when the person is the viewer (only the optional text can be: the own renew page is WP-07's).
     * False for a dependant, on their optional page and on their renew page alike: the page then
     * shows the "Acting for" bar and each tick names them.
     */
    own: boolean;
    /** The sign-up texts asked of this person, with what changed (the shape of WP-07's renew page). */
    documents: (ConsentDocument & {
        changes: string[];
    })[];
    /** AI listening was withdrawn alone and stays off: "AI listening: off (your choice)" (decision 24). */
    aiListeningOff: boolean;
    problem: AuthProblem | null;
    actions: {
        /** POST { ticks, versions, shownLocale: documents[0].locale }: rows on the texts of this page, the viewer as giver. */
        submit: string;
        back: string;
    };
};

// ---------------------------------------------------------------- Data rights (group D)

/** One data-rights request (decision 29) of a person the viewer may ask for. */
export type DataRequestRow = {
    requestId: string;
    person: PersonRef;
    type: DataRequestType;
    status: DataRequestStatus;
    origin: 'request' | 'consent_withdrawal' | 'operations' | 'restore';
    createdAt: string;
    dueAt: string;
    closedAt: string | null;
    /** The outcome written by operations when done or refused; null otherwise. */
    outcome: string | null;
    /** An export: its file's state and the downloads left (decision 30); null for other types. */
    export: {
        status: 'queued' | 'running' | 'ready' | 'failed' | 'expired';
        expiresAt: string | null;
        downloadsLeft: number;
    } | null;
    /** POST: any open status, no step-up; null once closed, and for a copy operations asked for of a removed family member. */
    cancelUrl: string | null;
    /** GET: step-up and cool-off; null unless the export is ready with downloads left. */
    downloadUrl: string | null;
    /**
     * An accepted deletion (CR-28): set exactly while `status` is `switched_off`, a word `DataRequestStatus` gets when the
     * old props go (the lead, at the merge of F4), so read this first. `eraseAfter` is the last day to come back and
     * `datePassed` says it is over but nothing is deleted yet. `keepUrl`: POST, for a dependant the viewer manages; the
     * own account is kept at the sign-in gate. Optional until F1 sends it.
     */
    switchedOff?: {
        eraseAfter: string;
        datePassed: boolean;
        keepUrl: string | null;
    } | null;
};

/** PA-97 My data rights (WB-27): GET /app/account/data-rights. */
export type DataRightsPageProps = {
    tabs: AccountTab[];
    /**
     * The people the viewer may ask for: the own person, each dependant managed, and a dependant removed
     * inside the restore window (`removed`: an export only, decision 49).
     */
    people: (PersonRef & {
        removed: boolean;
        /** POST { type, details }: step-up and cool-off for export and deletion. */
        requestUrl: string;
        /**
         * On the own person only: the names of the dependants nobody else could keep (the "two waits" sentence), empty
         * when there is none. Optional until F1 sends it.
         */
        soleManagerOf?: string[];
        /** On the own person only: they hold a family whose other adults cannot take it over, so it must be handed over first. */
        handOverFirst?: boolean;
        /** What they should know before asking; it stops nothing. The words are `accounts.data_rights.warning.<word>`. */
        deletionWarnings?: 'open_complaint'[];
    })[];
    /** `data_rights.deletion_wait_days`, for the {days} sentences. Optional until F1 sends it. */
    deletionWaitDays?: number;
    /** `retention.backups.days`: so long what was deleted lives on in sealed copies. */
    copyDays?: number;
    /** `?person={uuid}` when that person is in `people`, else null; the page starts on this person. `people[0]` is the own person. */
    selectedPersonId: string | null;
    /**
     * The viewer's own requests: any type, for the own person and each dependant managed. For a removed dependant
     * inside the restore window its export requests only, never a correction or a deletion (decision 49). To a manager
     * of the group a dependant was removed from, also the exports operations asked for them, past the window too
     * (decision 30 after review RW8D1). Nobody else's.
     */
    requests: Paginated<DataRequestRow>;
    /** `data_rights.export_link_hours` and `data_rights.export_max_downloads`, for the "ready" sentence. */
    exportLinkHours: number;
    exportMaxDownloads: number;
    stepUp: AccountStepUp;
    problem: AuthProblem | null;
};

/**
 * "Keep your account?" (component `patient/auth/keep-account`, decision 51): GET /app/sign-in/gates/keep-account, a guest
 * whose sign-in stands at the gate of a switched-off account. The page file is F4's; the lead adds the component to
 * `AccountsPageComponents` with it.
 */
export type KeepAccountPageProps = {
    /** The last day to come back. */
    eraseAfter: string;
    /** That day is over and nothing is deleted yet: the account can still be kept. */
    datePassed: boolean;
    /** The required text to tick before "Keep"; null when the consent stands. */
    consent: AccountConsentText | null;
    problem: AuthProblem | null;
    actions: {
        /** POST { choice: 'keep' | 'delete', ticks, versions, shownLocale } (the last three only with `consent`). */
        submit: string;
    };
};

// ---------------------------------------------------------------- Lost number and objection (group D)

/**
 * PA-98 "I lost my old number" (guest, three steps on one page, decision 37): GET /app/lost-number.
 * ASSUMPTION (accepted 22 Dec): on the web the single-use `phone_move` ticket stays in the server session (as WP-07's web
 * sign-up ticket does), so no prop holds it; the API answer carries it.
 */
export type LostNumberPageProps = {
    step: 'number' | 'code' | 'form' | 'done';
    /** The new number the code went to, masked; null on the number step. */
    newPhoneMasked: string | null;
    codeLength: 6;
    resendAfterSeconds: number;
    /** Many people ask for codes today, so one may not come; the same for every number (plan-WP-15 decision 6). */
    manyAskForCodes?: boolean;
    /** `uploads.max_original_mb`, for the FileUpload kit piece (images only, JPEG or PNG). */
    maxUploadMb: number;
    evidenceKinds: ('nid_photo' | 'birth_certificate')[];
    problem: AuthProblem | null;
    /** `/dev/messages` on a developer PC in sample mode; null on every other server. */
    devMessagesUrl: string | null;
    actions: {
        /** POST { phone }: the server sets the purpose phone_move_new. */
        sendCode: string;
        /** POST { phone, code }. */
        verifyCode: string;
        /** POST multipart { old_phone, name, birth_date, evidence_kind, evidence }. */
        submit: string;
        /** Back to the number step. */
        changeNumber: string;
        signIn: string;
    };
};

/**
 * The old-number objection link (decision 37): GET /phone-move/object/{token} asks, POST (CSRF) objects. `moved`: support
 * approved the move before the owner objected; nothing is stopped here any more, the newest text message can lock the account.
 */
export type NumberMoveObjectPageProps = {
    /**
     * `noted`: the request asks to give the account back to a number it left, and it is not stopped by this link: staff now
     * know that both sides say the account is theirs, and call both numbers.
     */
    state: 'confirm' | 'done' | 'noted' | 'moved' | 'invalid';
    /**
     * A way back: the request asks to give the account back to a number it left. In `confirm` the press then stops nothing,
     * and in `moved` no later text message can lock the account. Always true in `noted`, false in `done` and `invalid`.
     */
    returns: boolean;
    actions: {
        /** POST; null unless state is confirm. */
        confirm: string | null;
        home: string;
    };
};

/** Every WP-08 patient and website Inertia component and its props: the arbiter for the step-4 wiring test. */
export type AccountsPageComponents = {
    'patient/account/profile': ProfilePageProps;
    'patient/account/family': FamilyPageProps;
    'patient/account/family-member': FamilyMemberPageProps;
    'patient/account/add-dependant': AddDependantPageProps;
    'patient/account/invite-adult': InviteAdultPageProps;
    'patient/account/invitations': InvitationsPageProps;
    'patient/account/caregivers': CaregiversPageProps;
    'patient/account/caregiver-link': CaregiverLinkPageProps;
    'patient/account/sharing': SharingPageProps;
    'patient/account/access-log': AccessLogPageProps;
    'patient/account/consents': ConsentsPageProps;
    'patient/account/consent-renew-person': ConsentRenewPersonPageProps;
    'patient/account/data-rights': DataRightsPageProps;
    'patient/account/own-account': OwnAccountPageProps;
    'patient/account/own-account-stay': OwnAccountStayPageProps;
    'patient/account/preferences': PreferencesPageProps;
    'patient/auth/lost-number': LostNumberPageProps;
    'patient/auth/keep-account': KeepAccountPageProps;
    'website/number-move-object': NumberMoveObjectPageProps;
};

/** A request about a paper this doctor signed (plan-WP-19 decision 27). `details` is HEALTH DATA, in the patient's own words. */
export type CorrectionRow = {
    requestId: string;
    patient: string;
    details: string;
    askedAt: string;
    dueAt: string;
    /** The consults with this patient in which this doctor signed something; the paper is corrected there. */
    papers: { at: string; url: string }[];
    /** POST { answer: 'corrected' | 'refused', words }; null while the patient has switched the account off. */
    answerUrl: string | null;
};

/** component `console/corrections/index` */
export type CorrectionsPage = {
    requests: Paginated<CorrectionRow>;
};
