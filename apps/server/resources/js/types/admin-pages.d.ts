// The props contract of every WP-09 admin page (plan-WP-09 step 1, written by the lead).
// Group F builds the pages against it with stub props; groups A to D's controllers send exactly these
// keys (a Pest test renders each Inertia page and checks the component name and the prop keys, step 4).
// Every URL a page posts to arrives as a prop: the pages never build a URL themselves.
// Every list the policy filters is filtered on the server: a page shows what it gets and hides
// nothing itself (decision 7). A save sends back the version it was given (decision 53): `version`
// for a row, `expectedVersion` for a setting level, `basedOnVersion` for a CMS draft, `brandVersion`
// for the brand, `rolesVersion` for a staff member's roles. A stale save answers 409 `stale_write`
// and the page is visited again with fresh props (no form code needed).
// Component names are the keys of AdminPageComponents at the end of this file.
import type { AuditEntry } from '@/kit/data/audit-trail';
import type { Paginated } from '@/kit/data/list-query';

/** A Dhaka-time ISO 8601 string from the server (the kit formats it, DD/MM/YYYY). */
export type IsoTime = string;

/** One text in both languages; the page picks by its locale. */
export type Bilingual = { bn: string; en: string };

/** What a write needs from the person: a reason always, a fresh step-up when `stepUp` is true. */
export type WriteRules = { stepUp: boolean };

/** A setting's value as JSON (shape by type, decision 9); money in whole taka, bp as integer. */
export type SettingValue =
    | null
    | boolean
    | number
    | string
    | string[]
    | number[]
    | { [key: string]: SettingValue };

export type SettingType =
    | 'bool'
    | 'int'
    | 'duration'
    | 'money_taka'
    | 'bp'
    | 'text'
    | 'enum'
    | 'text_list'
    | 'int_list'
    | 'json'
    | 'file';

export type ScopeType =
    | 'global'
    | 'role'
    | 'area'
    | 'speciality'
    | 'doctor'
    | 'partner';

export type StepUpClass = 'none' | 'money' | 'role' | 'brand' | 'spec';

// ---------------------------------------------------------------- Settings (AD-32, AD-33; group A)

/** One row of the settings list: only what the policy lets this user see (decision 7). */
export type SettingListRow = {
    key: string;
    group: string;
    label: Bilingual;
    type: SettingType;
    /** Null when the user may open the history but not see the value (the approver). */
    value: SettingValue;
    canSeeValue: boolean;
    canEdit: boolean;
    canSeeHistory: boolean;
    sensitive: boolean;
    stepUpClass: StepUpClass;
    /** Overrides below global, counted (no values). */
    overrideCount: number;
    /** The next scheduled change of any scope, when the user may see the value. */
    nextScheduledAt: IsoTime | null;
    showUrl: string;
};

/** component `admin/settings/index` */
export type SettingsIndexPageProps = {
    settings: Paginated<SettingListRow>;
    /** The groups that hold at least one listed key (no count of hidden keys). */
    groups: { key: string; label: Bilingual }[];
    filters: {
        group: string | null;
        q: string | null;
        scope: ScopeType | null;
    };
};

/** The definition the editor is driven by (decision 9), the parts the page needs. */
export type SettingDefinitionProp = {
    key: string;
    label: Bilingual;
    description: Bilingual;
    type: SettingType;
    min: SettingValue;
    max: SettingValue;
    allowed: SettingValue;
    scopes: ScopeType[];
    /** `now` or `new_records` (the effect note of the confirm dialog). */
    effect: 'now' | 'new_records';
    sensitive: boolean;
    needsStepUp: boolean;
    stepUpClass: StepUpClass;
    /** The default the global level falls back to. */
    default: SettingValue;
};

/** One level that holds a value: global, or an override with its target's name. */
export type SettingLevel = {
    scope: ScopeType;
    /** Null on global. */
    scopeId: string | null;
    /** The target's name (role, upazila, speciality, doctor); null on global. */
    scopeLabel: string | null;
    value: SettingValue;
    /** True when the level was cleared and holds nothing (decision 3). */
    isCleared: boolean;
    /** settings.version of this level, sent back as `expectedVersion` (decision 4); 0 when none. */
    expectedVersion: number;
    /** DELETE { expectedVersion, reason, effectiveFrom? }; null on global or without edit right. */
    clearUrl: string | null;
};

/** One scheduled change of any scope (decision 5a). */
export type ScheduledSettingChange = {
    changeId: string;
    scope: ScopeType;
    scopeId: string | null;
    scopeLabel: string | null;
    action: 'set' | 'clear';
    value: SettingValue;
    effectiveFrom: IsoTime;
    changedBy: string;
    /** POST { reason, expectedVersion }; null without edit right. */
    cancelUrl: string | null;
};

/** component `admin/settings/show` (the editor with overrides and scheduled changes) */
export type SettingShowPageProps = {
    definition: SettingDefinitionProp;
    canEdit: boolean;
    canSeeHistory: boolean;
    global: SettingLevel;
    overrides: SettingLevel[];
    scheduled: ScheduledSettingChange[];
    /** A value to start the editor with ("Use this value again" from the history, decision 11). */
    prefill: SettingValue | undefined;
    write: WriteRules;
    actions: {
        /** POST { value, scope, scopeId, effectiveFrom, expectedVersion }: checked value, effect note, cross-check result, warnings. */
        preview: string | null;
        /** PUT { value, scope, scopeId, effectiveFrom, expectedVersion, reason, confirmWarnings }. */
        save: string | null;
        history: string | null;
        /** GET ?q= (2 to 50 characters) per scope type that is not global. */
        scopeTargets: Partial<Record<ScopeType, string>>;
        back: string;
    };
};

/** What the preview answers (JSON, not a page). */
export type SettingPreview = {
    value: SettingValue;
    effect: 'now' | 'new_records';
    effectiveFrom: IsoTime;
    /** Cross-check problems block the save; warnings do not (decision 8). */
    problems: string[];
    warnings: string[];
};

export type SettingHistoryRow = {
    id: string;
    action: 'set' | 'clear' | 'cancel';
    scope: ScopeType;
    scopeLabel: string | null;
    oldValue: SettingValue;
    newValue: SettingValue;
    reason: string;
    changedBy: string;
    changedAt: IsoTime;
    effectiveFrom: IsoTime;
    /** Set when a later cancel row names this change. */
    cancelled: { by: string; at: IsoTime } | null;
    /** Opens the editor prefilled; null without edit right (decision 11). */
    useAgainUrl: string | null;
};

/** component `admin/settings/history` */
export type SettingHistoryPageProps = {
    definition: Pick<SettingDefinitionProp, 'key' | 'label' | 'type'>;
    history: Paginated<SettingHistoryRow>;
    actions: { back: string };
};

// ---------------------------------------------------------------- Brand (AD-38; group D)

export type BrandValues = {
    nameEn: string;
    nameBn: string;
    /** Null = the bundled Dorodi mark. */
    logo: { fileId: string; url: string } | null;
    /** Fixed token names (WP-06 decision 10) -> `#RRGGBB`. */
    colourTokens: Record<string, string>;
    supportPhone: string;
};

export type ContrastPair = {
    name: string;
    ratio: number;
    passes: boolean;
};

/** component `admin/brand/index` */
export type BrandPageProps = {
    values: BrandValues;
    /** Sent back as `brandVersion` on save (decision 26). */
    brandVersion: number;
    tokenNames: string[];
    /** The pairs of the saved values; the preview answers new ones. */
    contrast: ContrastPair[];
    write: WriteRules;
    actions: {
        /** POST { nameEn, nameBn, colourTokens, logoFileId }: { cssVars, contrast } (decision 27). */
        preview: string;
        /** POST multipart { file } (PNG, at most 1 MB): { fileId, url } (decision 25). */
        uploadLogo: string;
        /** PUT { ...values, logoFileId, brandVersion, reason }. */
        save: string;
        history: string;
    };
};

export type BrandHistoryRow = {
    id: string;
    key: string;
    oldValue: SettingValue;
    newValue: SettingValue;
    /** A logo row shows its picture (decision 28 serves a logo a brand save named). */
    oldLogoUrl: string | null;
    newLogoUrl: string | null;
    reason: string;
    changedBy: string;
    changedAt: IsoTime;
    brandVersion: number;
};

/** component `admin/brand/history` (decision 56) */
export type BrandHistoryPageProps = {
    history: Paginated<BrandHistoryRow>;
    actions: { back: string; useAgain: string };
};

// ---------------------------------------------------------------- Areas (AD-34; group D)

export type AreaLevel = 'division' | 'district' | 'upazila';

export type AreaNodeProp = {
    id: string;
    code: string;
    level: AreaLevel;
    nameBn: string;
    nameEn: string;
    sort: number;
    /** The stored flag; "partly on" is worked out by the page from coveredChildren (decision 22). */
    inCoverage: boolean;
    childCount: number;
    coveredChildCount: number;
    /** Row ETag, sent back as `version` (decision 53). */
    version: string;
    /** GET: this node's children; null on an upazila. */
    childrenUrl: string | null;
    /** PATCH { nameBn, nameEn, sort, version, reason }. */
    updateUrl: string;
    /** DELETE { reason }; 409 when used. */
    deleteUrl: string;
    historyUrl: string;
};

/** component `admin/areas/index` */
export type AreasPageProps = {
    /** The divisions, or the children of `parent`. */
    nodes: AreaNodeProp[];
    parent: Pick<AreaNodeProp, 'id' | 'nameBn' | 'nameEn' | 'level'> | null;
    actions: {
        /** PUT { changes: { area_id, in_coverage, version }[] (at most 500), reason }. */
        coverage: string;
        /** POST multipart { file, apply }: a preview first, then apply (decision 23). */
        import: string;
    };
};

// ---------------------------------------------------------------- Rule data (AD-25, 26, 27, 35; group C)

export type RuleSetKindProp =
    | 'medicine_rules'
    | 'danger_signs'
    | 'critical_values'
    | 'helplines'
    | 'hospitals';

export type RuleSetStatusProp = 'draft' | 'in_review' | 'active' | 'retired';

export type RuleSetVersionRow = {
    id: string;
    versionNo: number;
    status: RuleSetStatusProp;
    title: string;
    author: string;
    publisher: string | null;
    publishedAt: IsoTime | null;
    /** "Sample rules" badge. */
    sampleMode: boolean;
    showUrl: string;
};

/** component `admin/rule-data/index` (one literal route per kind, decision 46) */
export type RuleDataIndexPageProps = {
    kind: RuleSetKindProp;
    versions: Paginated<RuleSetVersionRow>;
    canManage: boolean;
    actions: {
        /** POST { title, changeNote, copyActive }; null without manage right. */
        createDraft: string | null;
    };
};

/** One column of the kind's table and CSV (RuleEntries::columns(), decision 19). */
export type RuleEntryColumn = {
    key: string;
    label: Bilingual;
    type: 'text' | 'number' | 'bool' | 'enum' | 'area';
    allowed: string[] | null;
};

export type RuleEntryRow = {
    id: string;
    values: Record<string, string | number | boolean | null>;
    /** PATCH { values } / DELETE; null unless the set is a draft and the user may manage. */
    updateUrl: string | null;
    deleteUrl: string | null;
};

/** component `admin/rule-data/show` */
export type RuleSetPageProps = {
    kind: RuleSetKindProp;
    set: RuleSetVersionRow & {
        changeNote: string;
        sendBackReason: string | null;
    };
    columns: RuleEntryColumn[];
    entries: Paginated<RuleEntryRow>;
    filters: { q: string | null };
    canManage: boolean;
    /** True for publish (decision 13, 15): the page asks the step-up first. */
    write: WriteRules;
    actions: {
        /** Null unless the set is a draft and the user may manage. */
        addEntry: string | null;
        reorder: string | null;
        /** POST multipart { file, confirmReplace } (decision 20). */
        import: string | null;
        submit: string | null;
        sendBack: string | null;
        publish: string | null;
        diff: string;
        history: string;
        back: string;
    };
};

export type RuleEntryChange = {
    naturalKey: string;
    fields: {
        field: string;
        old: string | number | boolean | null;
        new: string | number | boolean | null;
    }[];
};

/** component `admin/rule-data/diff` (decision 21) */
export type RuleSetDiffPageProps = {
    kind: RuleSetKindProp;
    set: RuleSetVersionRow;
    against: RuleSetVersionRow | null;
    added: Record<string, string | number | boolean | null>[];
    removed: Record<string, string | number | boolean | null>[];
    changed: RuleEntryChange[];
    actions: { back: string };
};

// ---------------------------------------------------------------- Roles (AD-07; group B)

export type RoleRow = {
    id: string;
    code: string;
    nameBn: string;
    nameEn: string;
    accountKind: string;
    isSystem: boolean;
    holderCount: number;
    showUrl: string;
};

/** component `admin/roles/index` */
export type RolesIndexPageProps = {
    roles: Paginated<RoleRow>;
    actions: {
        /** POST { sourceRoleId, code, nameBn, nameEn, reason } (staff kind, never ADM; decision 32). */
        duplicate: string;
    };
};

export type RolePermissionRow = {
    key: string;
    label: Bilingual;
    module: string;
    granted: boolean;
    touchesHealthData: boolean;
    /** Frozen both ways for this role (decision 31): the tick is shown, never enabled. */
    protected: boolean;
    /** Outside the role's ceiling (decision 55): never addable. */
    outsideCeiling: boolean;
    /**
     * The permission matrix letter of the role for this key (database/data/permission-matrix.php, step 4 F-A3):
     * A allow, S scoped, R with a written reason, O own record only (patient-side roles), N never (`-` reads N; a
     * trailing note mark is dropped). A custom role shows the letter of the system role it goes back to (the ceiling
     * rule, decision 55); null when the role has no matrix column.
     */
    letter: 'A' | 'S' | 'R' | 'O' | 'N' | null;
};

/** component `admin/roles/show` */
export type RoleShowPageProps = {
    role: RoleRow & {
        basedOn: Pick<RoleRow, 'id' | 'code' | 'nameBn' | 'nameEn'> | null;
        noHealthData: boolean;
        /** ADM's set is fixed by the matrix (decision 29): read-only page. */
        isFixed: boolean;
    };
    /** Row ETag, sent back as `version`. */
    version: string;
    permissions: RolePermissionRow[];
    write: WriteRules;
    actions: {
        /** PUT { add: string[], remove: string[], version, reason }; null when fixed. */
        savePermissions: string | null;
        /** DELETE { reason }: custom and unused roles only; null otherwise. */
        delete: string | null;
        history: string;
        back: string;
    };
};

// ---------------------------------------------------------------- Staff (AD-08; group B)

export type StaffRow = {
    userId: string;
    displayName: string;
    title: string | null;
    phoneMasked: string;
    roles: string[];
    status: 'active' | 'locked' | 'frozen';
    /** False while an invite or a reset waits for enrolment. */
    enrolled: boolean;
    isSample: boolean;
    /** The detail page is ADM only; null for OPS. */
    showUrl: string | null;
    /** users.last_login_at in Dhaka time (written by WP-07 at sign-in); null before the first sign-in (step 4 F-A5). */
    lastSignInAt: IsoTime | null;
};

export type StaffRoleOption = {
    code: string;
    nameBn: string;
    nameEn: string;
    /** ADM and roles holding foundation.roles.manage: never at invite, only once enrolled (decisions 36, 37). */
    needsEnrolment: boolean;
    /**
     * The staff page only: giving this role waits for a second admin, because it gives admin power and
     * another usable admin exists besides this admin and the account (the owner's decision B).
     */
    waitsForSecondAdmin?: boolean;
};

/** component `admin/staff/index` */
export type StaffIndexPageProps = {
    staff: Paginated<StaffRow>;
    filters: { role: string | null; status: string | null; q: string | null };
    roleOptions: StaffRoleOption[];
    actions: {
        /** POST { phone, phoneAgain, displayName, title, email, roles, reason }; null for OPS. */
        invite: string | null;
        /** Per row, keyed by user id: lock and unlock (OPS may lock non-staff only; the Action decides). */
        lock: Record<string, string>;
        unlock: Record<string, string>;
    };
};

/** component `admin/staff/show` */
export type StaffShowPageProps = {
    profile: {
        userId: string;
        displayName: string;
        title: string | null;
        bmdcNumber: string | null;
        phoneMasked: string;
        status: 'active' | 'locked' | 'frozen';
        isSample: boolean;
        /** Profile row ETag (key user_id), sent back as `version` (decisions 35, 53). */
        version: string;
    };
    roles: {
        codes: string[];
        /** The set version (ETag::ofSet), sent back as `rolesVersion` (decision 37). */
        rolesVersion: string;
        /**
         * Only on a partner account: its roles come with its partner (decision 37; WP-22), so `actions.setRoles` is
         * null, `roleOptions` is empty and the page says why (verifier round 2, R2-L1).
         */
        closedReason?: 'partner_account';
    };
    /** Empty on a partner account. */
    roleOptions: StaffRoleOption[];
    secondStep: {
        method: 'pin' | 'totp' | null;
        enrolled: boolean;
        enrolUntil: IsoTime | null;
    };
    /** The admin's own account: roles, BMDC and phone are not changeable here (403 on the server too). */
    isSelf: boolean;
    /** The target holds or ever held ADM: a reset or a phone change waits for a second admin (decisions 38, 54; FIX-1; decision A). */
    needsApprover: boolean;
    /** The requests on this account that wait for a second admin (WP-09 security review, FIX-1). */
    approvals: StaffApprovalRow[];
    write: WriteRules;
    actions: {
        /** PATCH { displayName, title, version, reason }. */
        updateProfile: string;
        /** PUT { bmdcNumber, version, reason }; null on one's own profile. */
        setBmdc: string | null;
        /** POST { phone, phoneAgain, reason }; null on one's own account. An admin's number waits for a second admin. */
        changePhone: string | null;
        /** PUT { roles, rolesVersion, reason }; null on one's own account and on a partner account. */
        setRoles: string | null;
        lock: string | null;
        unlock: string | null;
        resetSecondStep: string | null;
        reopenInvite: string | null;
        history: string;
        back: string;
        /** GET: every request that waits for a second admin. */
        approvals: string;
    };
};

/**
 * A change that waits for a second admin (WP-09 security review, FIX-1): a change to an admin account,
 * or new roles with admin power (the owner's decision B).
 */
export type StaffApprovalRow = {
    approvalId: string;
    action:
        | 'staff_phone_change'
        | 'second_step_reset'
        | 'staff_roles_admin_grant';
    targetUserId: string;
    targetName: string;
    targetUrl: string;
    requestedByName: string;
    reason: string;
    /** The new number, last three digits only (a phone change). */
    newPhoneMasked: string | null;
    /** The whole role set asked for (new roles with admin power), sorted. */
    roleCodes?: string[] | null;
    /** This admin asked for it. */
    isMine: boolean;
    createdAt: IsoTime;
    expiresAt: IsoTime;
    /**
     * The requester is locked or no longer an admin (StaffApprovals::isActiveAdmin), so the
     * request cannot be approved: approveUrl is null and the row says why; refuse stays. The
     * server sends it on every row (optional only for older fixtures; absent reads as false).
     */
    requesterInactive?: boolean;
    /** POST, step-up; null for the requester, for the account itself and when requesterInactive. */
    approveUrl: string | null;
    /** POST, step-up; null for the requester and for the account itself. */
    refuseUrl: string | null;
    /** POST; only for the requester. */
    cancelUrl: string | null;
};

/** GET /admin/staff-approvals (FIX-1). */
export type StaffApprovalsPageProps = {
    approvals: Paginated<StaffApprovalRow>;
};

// ---------------------------------------------------------------- Content (AD-39, AD-40; group D)

export type CmsKind = 'page' | 'faq' | 'legal' | 'post' | 'service';

export type CmsStatus = 'draft' | 'published';

export type CmsLanguageCell = {
    entryId: string;
    status: CmsStatus;
    title: string;
    isLegalDraft: boolean;
    scheduledFor: IsoTime | null;
    editUrl: string;
};

/** One slug with its two languages (decision 42). */
export type CmsSlugRow = {
    slug: string;
    kind: CmsKind;
    sort: number;
    bn: CmsLanguageCell | null;
    en: CmsLanguageCell | null;
};

/** component `admin/cms/index` (`pages` AD-39 or `posts` AD-40, decision 46) */
export type CmsIndexPageProps = {
    type: 'pages' | 'posts';
    entries: Paginated<CmsSlugRow>;
    kinds: CmsKind[];
    filters: {
        kind: CmsKind | null;
        status: CmsStatus | null;
        q: string | null;
    };
    actions: {
        /** POST { kind, slug, titleBn, titleEn }: both languages at once. */
        create: string;
    };
};

/** One block of decision 39 (closed set; validated on the server by CmsBlocks). */
export type CmsSpan = {
    text: string;
    marks?: ('bold' | 'italic')[];
    href?: string;
};

export type CmsBlock =
    | { type: 'heading'; level: 2 | 3; text: string }
    | { type: 'paragraph'; spans: CmsSpan[] }
    | { type: 'list'; ordered: boolean; items: CmsSpan[][] }
    | { type: 'faq'; question: string; answer: CmsSpan[] }
    | { type: 'callout'; tone: 'info' | 'warning'; spans: CmsSpan[] }
    | {
          type: 'image';
          fileId: string;
          /**
           * Display link of the picture, added by the server and stripped again on save. Null when the picture
           * was taken back (no live CMS original any more): show a placeholder, never a broken picture (step 4).
           */
          url: string | null;
          alt: string;
          caption: string | null;
      }
    | { type: 'button'; label: string; href: string }
    | { type: 'divider' };

export type CmsVersionRow = {
    id: string;
    versionNo: number;
    editedBy: string;
    createdAt: IsoTime;
    isPublished: boolean;
    isScheduled: boolean;
    /** POST: copies this version into a new one (decision 40). */
    restoreUrl: string;
};

/** The topics card of a post (plan-WP-10 decision 22a). `chosen` belongs to the row version `entry.version`. */
export type CmsEntryTopics = {
    /** Topic ids in the editor's order; each is among `options`. */
    chosen: string[];
    /** Every topic, by order then web address; a switched-off one may be picked, the website does not show it. */
    options: {
        id: string;
        nameBn: string;
        nameEn: string;
        isActive: boolean;
    }[];
    /** Setting site.post_topics_max. A post may hold more after it was lowered; its next save must fit. */
    max: number;
    /** PUT { topics: ids in order, version }. Refused: topic_gone (422, words on `topics`), stale_write (409). */
    saveUrl: string;
    /** The page of the topics. */
    listUrl: string;
};

/** component `admin/cms/edit` */
export type CmsEditPageProps = {
    entry: {
        id: string;
        kind: CmsKind;
        slug: string;
        locale: 'bn' | 'en';
        status: CmsStatus;
        isLegalDraft: boolean;
        sort: number;
        /** Row ETag for the order number, sent back as `version` (decision 42a). */
        version: string;
        publishedVersionNo: number | null;
        scheduledVersionNo: number | null;
        scheduledFor: IsoTime | null;
    };
    /** The other language of the same slug. */
    sibling: { locale: 'bn' | 'en'; entryId: string; editUrl: string } | null;
    /** The newest version, the start of the editor; sent back as `basedOnVersion`. */
    draft: {
        versionNo: number;
        title: string;
        summary: string | null;
        blocks: CmsBlock[];
        seo: { title: string | null; description: string | null };
    };
    versions: CmsVersionRow[];
    /** ADM with settings.edit: "Publish as final" on a legal entry, with a fresh step-up (decision 43). */
    canPublishAsFinal: boolean;
    canClearLegalDraft: boolean;
    /**
     * DELETE { reason } link of each live picture the draft names, keyed by file id (decision 44, step 4 F-C2).
     * A picture taken back has none. Kept outside the blocks because a save strips only `url` from an image
     * block. A picture uploaded on the page gets its link from the upload answer (CmsImageUploadAnswer).
     * Refused with 409 image_in_use (words on `file`) while a published or scheduled version names it.
     */
    imageDeleteUrls: Record<string, string>;
    /** null for every kind but a post. */
    topics: CmsEntryTopics | null;
    actions: {
        /** POST { title, summary, blocks, seo, basedOnVersion }. */
        saveVersion: string;
        /** POST { versionId, scheduledFor?, asFinal? }. */
        publish: string;
        unpublish: string;
        /** POST { set: boolean, reason }. */
        legalDraft: string | null;
        /** PATCH { sort, version } (no reason, decision 42a). */
        order: string;
        /** POST multipart { file } (PNG or JPEG): CmsImageUploadAnswer (decision 44). */
        uploadImage: string;
        history: string;
        back: string;
    };
};

/** The JSON answer (201) of `actions.uploadImage`: the new picture, its display link and its DELETE { reason } link. */
export type CmsImageUploadAnswer = {
    fileId: string;
    url: string;
    deleteUrl: string;
};

// ---------------------------------------------------------------- Blog topics (plan-WP-10 decision 22a)

export type CmsTopicRow = {
    id: string;
    slug: string;
    nameBn: string;
    nameEn: string;
    sort: number;
    /** Only the public website looks at it. */
    isActive: boolean;
    /** Posts that use it; the bn and the en entry of a post count once. */
    posts: number;
    /** Row ETag, sent back as `version`. */
    version: string;
    /** PATCH { nameBn, nameEn, sort, isActive, version }; a `slug` is refused. */
    updateUrl: string;
    /** DELETE { version }; 409 topic_in_use (words on `topic`) while a post uses it. */
    deleteUrl: string;
};

/** component `admin/cms/topics` */
export type CmsTopicsPageProps = {
    /** Every topic, by order then web address: at most 100, so never a next page. */
    topics: Paginated<CmsTopicRow>;
    /** POST { slug, nameBn, nameEn, sort }; words on `topic` when there are 100. */
    actions: { create: string };
};

// ---------------------------------------------------------------- Record history (decision 48; lead, step 4)

/** component `admin/history` (roles, staff, rule data, areas, CMS entries) */
export type RecordHistoryPageProps = {
    subject: {
        type: 'role' | 'staff' | 'rule_set' | 'area' | 'cms_entry';
        label: string;
    };
    /** Cursor mode, newest first (AuditTrailReader::forModel()). */
    history: Paginated<AuditEntry>;
    actions: { back: string };
};

/** Every WP-09 Inertia component and its props: the arbiter for the step-4 wiring test. */
export type AdminPageComponents = {
    'admin/settings/index': SettingsIndexPageProps;
    'admin/settings/show': SettingShowPageProps;
    'admin/settings/history': SettingHistoryPageProps;
    'admin/brand/index': BrandPageProps;
    'admin/brand/history': BrandHistoryPageProps;
    'admin/areas/index': AreasPageProps;
    'admin/rule-data/index': RuleDataIndexPageProps;
    'admin/rule-data/show': RuleSetPageProps;
    'admin/rule-data/diff': RuleSetDiffPageProps;
    'admin/roles/index': RolesIndexPageProps;
    'admin/roles/show': RoleShowPageProps;
    'admin/staff/index': StaffIndexPageProps;
    'admin/staff/show': StaffShowPageProps;
    'admin/staff/approvals': StaffApprovalsPageProps;
    'admin/cms/index': CmsIndexPageProps;
    'admin/cms/edit': CmsEditPageProps;
    'admin/cms/topics': CmsTopicsPageProps;
    'admin/history': RecordHistoryPageProps;
};
