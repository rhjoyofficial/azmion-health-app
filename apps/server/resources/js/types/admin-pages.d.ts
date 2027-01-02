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
        /** POST { nameEn, nameBn, colourTokens, logoFileId }: { cssVars, contrast, warnings: string[] } (decision 27). */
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
    | 'hospitals'
    | 'helper_topics'
    | 'medicine_explanations';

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
        /** POST { set: boolean, reason, version }: a clear is refused without the version of the page. */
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

// ---------------------------------------------------------------- Accounts (WP-08; plan-WP-08 step 1, the lead)
// The nine WP-08 admin pages (plan-WP-08 Files, Web; Interfaces 7). The rules at the top of this file hold.
// Health data stands on one page only: `admin/data-rights/show` (AD-23) carries the blood group of a correction
// (`correction.bloodGroup`) and what the patient wrote (`request.details`, which may name an allergy or a condition);
// opening it writes an access_logs row (decision 35). No other page here carries any.
// Every write takes a written reason. When a write needs a fresh step-up, the server answers the Inertia visit with a
// 303 back to the page and the problem step_up_required flashed (shared prop `problem`), and the shared admin prompts
// open the dialog (403 step_up_required is the answer to a JSON caller only).
// ASSUMPTION (accepted 22 Dec): that is why these pages carry no `write` rules of their own.

/** A patient relationship (plan-WP-08 decision 13). */
export type FamilyRelationship =
    | 'son'
    | 'daughter'
    | 'father'
    | 'mother'
    | 'grandparent'
    | 'grandchild'
    | 'spouse'
    | 'sibling'
    | 'other';

/** One family group of a looked-up account, read-only (decision 36, R26): names, roles, relationships, dates. */
export type LookedUpFamily = {
    groupId: string;
    name: string;
    members: {
        /** The id the staff forms ask for (a legal hold, the consent log), shown as text to copy. */
        personId: string;
        name: string;
        role: 'holder' | 'adult' | 'dependant';
        relationship: FamilyRelationship | null;
        joinedAt: IsoTime;
    }[];
};

/**
 * The one patient account an exact phone found (decision 36). The search reads patient accounts only: a number held by
 * a doctor, partner or staff account, or by nobody, answers exactly like no match.
 */
/**
 * What the lock of an account is. `staff`: staff locked it, and an unlock only opens it. `left_number`: it is locked for the
 * holder of a number it left (decision 37, the way back), by the link that number got after the move or by an admin. Say
 * this beside the unlock button: unlocking says that the number the account has NOW is the owner's, it ends the way back, and
 * the next sign-in needs a new PIN.
 */
export type AccountLock = {
    for: 'staff' | 'left_number';
    /** Null for `staff`, and when the event is no longer kept. */
    by: 'link' | 'admin' | null;
    at: IsoTime | null;
};

export type LookedUpAccount = {
    userId: string;
    /** The person of this login, never the user id: what the staff forms ask for, shown as text to copy. */
    personId: string;
    name: string;
    phoneMasked: string;
    kind: 'patient';
    status: 'active' | 'locked' | 'closed' | 'erased';
    createdAt: IsoTime;
    lastSignInAt: IsoTime | null;
    /**
     * A switched-off account (CR-28): the last day on which the person may come back, the same moment as
     * `switchedOff.eraseAfter` on the data request and as the day the patient reads. That day itself still counts, up to
     * 23:59:59 in Dhaka; after it the record is erased. Null while no accepted deletion waits. Optional until F1 sends it.
     */
    switchedOffUntil?: IsoTime | null;
    deviceCount: number;
    openDataRequests: number;
    /** Empty for an account that is in no group. */
    families: LookedUpFamily[];
    /**
     * The dependants removed from the families this person manages, latest first; empty when there is none. AD-23 opens
     * a request for one of them by `personId` (decision 49).
     */
    removedDependants: {
        personId: string;
        name: string;
        /** The time of the removal; the page shows its day. */
        removedOn: IsoTime;
    }[];
    /**
     * The search was for a number this account left, not for the one it has (decision 37): when it left it; null when the
     * account holds the number that was searched.
     */
    leftNumberAt: IsoTime | null;
    /** How it left: a move two staff decided, or one with a code to both numbers; null with `leftNumberAt`. */
    leftNumberBy: 'support' | 'both_codes' | null;
    /** Null unless `status` is locked. */
    lock: AccountLock | null;
    actions: {
        /** POST { reason } (foundation.users.lock); null when already locked or without the key. */
        lock: string | null;
        /** POST { reason } (foundation.users.unlock, ADM); null unless locked, or without the key. */
        unlock: string | null;
        /**
         * POST { reason } (ADM): locks the account for the holder of the number that was searched, who may then ask for it
         * back on the lost-number page. Null unless `leftNumberAt` is set, and when it is locked that way already.
         */
        lockForReturn: string | null;
        /** POST { reason }: every device signed out. */
        signOutAll: string;
        /**
         * GET the record history page (type `account`), under the id of this look-up and never under a user id: it
         * works only while the look-up lives, counts against `patient_lookup` and is logged like it (decision 36).
         */
        history: string;
    };
};

/**
 * component `admin/accounts/lookup`: AD-09 (accounts.patient_lookup; exact phone only). GET /admin/accounts is the empty
 * form; the search is a POST that leads to GET /admin/accounts/lookups/{lookup}, a short-lived server-side id that holds
 * no phone. The phone and the reason never sit in a URL (decision 36).
 */
export type AccountLookupPageProps = {
    /**
     * A search was made (phone and reason given); with `account` null it found no patient account, and the page says
     * the same words whoever else may hold the number.
     */
    searched: boolean;
    /**
     * Null before a search and when nothing matched. ASSUMPTION (accepted 22 Dec): the typed phone and reason are not
     * sent back (the field starts empty again); the masked phone of the result is shown instead.
     */
    account: LookedUpAccount | null;
    actions: {
        /** POST { phone, reason } (reason 10 to 300), never a GET: leads to this page with the result. */
        search: string;
        /** GET the queue of open number moves (AD-09 only links to it, decision 36); null without accounts.phone_move.approve. */
        phoneMoves: string | null;
    };
};

/** What became of the other requests for the same account in the last 90 days (decision 37). */
export type EarlierMoves = {
    /** The owner stopped so many of them. */
    objected: number;
    /** Staff refused so many of them. */
    refused: number;
    lastObjectedAt: IsoTime | null;
};

/** One open support number move in the queue (decision 37). */
export type PhoneMoveRow = {
    requestId: string;
    /** Mark a true row: the holder of a number the account LEFT asks for it back (see PhoneMovePageProps). */
    returns: boolean;
    accountName: string;
    /** The account's number (the old one), masked. */
    oldPhoneMasked: string;
    newPhoneMasked: string;
    status: 'pending' | 'verified';
    nameMatched: boolean;
    birthDateMatched: boolean;
    /** Mark a row whose counts are not 0: this request is not the first for the account. */
    earlier: EarlierMoves;
    /** Mark a row above 0: so often another number asked for the same account meanwhile. */
    otherClaims: number;
    createdAt: IsoTime;
    url: string;
};

/** component `admin/accounts/phone-moves`: GET /admin/phone-moves (accounts.phone_move.approve), pending and verified, oldest first. */
export type PhoneMovesPageProps = {
    moves: Paginated<PhoneMoveRow>;
};

/** One evidence image of a move: served only to staff working the request, each view logged (decision 37). */
export type PhoneMoveEvidence = {
    evidenceId: string;
    kind: 'nid_photo' | 'birth_certificate';
    /** GET /admin/phone-moves/{req}/evidence/{evidence}. */
    url: string;
};

/**
 * One change in the account's families since the move that a way back undoes, which the approval does NOT undo: "Ask the owner
 * about these on the phone." `holder_given`: the family was handed to {name}, who was in it before. `dependant_removed`: {name}
 * was removed from it, and can be restored for a limited time. `family_left`: the account is no longer in it (`name` is null).
 */
export type ChangedSinceMove = {
    what: 'holder_given' | 'dependant_removed' | 'family_left';
    familyName: string;
    name: string | null;
    at: IsoTime;
};

/**
 * The move a way back undoes. Say above it, in these words: "This account moved away from this number on {leftAt}, by
 * {support | both codes}. The link sent to this number locked it on {lockedAt}. The holder of this SIM may be the owner, or
 * somebody who has the owner's old phone." With `lockedBy` admin the second sentence is "An admin locked it on {lockedAt}
 * after somebody asked by this number."
 */
export type FirstMove = {
    /** The oldest first; show it before the decision and after it, titled "Changed since the move". */
    changedSince: ChangedSinceMove[];
    leftAt: IsoTime | null;
    leftBy: 'support' | 'both_codes';
    /** Null for both when the event is no longer kept: leave that sentence out. */
    lockedAt: IsoTime | null;
    lockedBy: 'link' | 'admin' | null;
    /** What was checked then; all null for a move with both codes, which nobody checked. */
    nameMatched: boolean | null;
    birthDateMatched: boolean | null;
    checkedByName: string | null;
    /** The viewer is that checker: they may neither check nor approve the way back. */
    viewerChecked: boolean;
    checkNote: string | null;
    oldNumberAnswer: 'knows' | 'does_not_know' | 'no_answer' | null;
    approvedByName: string | null;
    /** Kept while the account is locked for this number: show them beside the photos of the way back. */
    evidence: PhoneMoveEvidence[];
};

/** component `admin/accounts/phone-move`: GET /admin/phone-moves/{req} (two different people decide, decision 37). */
export type PhoneMovePageProps = {
    move: {
        requestId: string;
        /**
         * The way back after a wrong move: the holder of a number the account left (`newPhoneMasked`) asks for it back from the
         * number it has now (`oldPhoneMasked`). The account is locked meanwhile, and the approval opens it. Both numbers are
         * called and both answers written: here `old_number_answer` does_not_know saves the check. When it stays unclear,
         * nobody approves.
         */
        returns: boolean;
        /** Set exactly when `returns` is true. */
        firstMove: FirstMove | null;
        accountName: string;
        /** The account's number while the move is open; null once it is closed. */
        oldPhoneMasked: string | null;
        /** `new_phone_enc` is cleared at completion or refusal, so null then. */
        newPhoneMasked: string | null;
        status: 'pending' | 'verified' | 'completed' | 'rejected';
        nameMatched: boolean;
        birthDateMatched: boolean;
        earlier: EarlierMoves;
        /** How often this number asked for this account: a second try only adds a photo (three at most), the first matches stay. */
        tries: number;
        /** How often ANOTHER number asked for this account while the request waits: one of them is not the owner. */
        otherClaims: number;
        /** How often this number asked for ANOTHER account while the request waits; those opened nothing. */
        otherAccounts: number;
        /** Only an admin may approve: the owner stopped another request in the last 30 days, or otherClaims is not 0. */
        needsAdmin: boolean;
        /** Whoever reads the page may approve it once its time has come. */
        viewerMayApprove: boolean;
        /**
         * The owner said "This was not me" (the request is then rejected); null otherwise. With `returns` it is not rejected: the
         * number of now objected, and the page says "Both sides say the account is theirs."
         */
        objectedAt: IsoTime | null;
        createdAt: IsoTime;
        /** When the warning was sent to the old number; null when none could be sent: say so, nobody can approve until then. */
        ownerWarnedAt: IsoTime | null;
        /** The earliest time of an approval, ownerWarnedAt and the wait the request was opened with; null once closed and while the owner was not warned. */
        approvableAt: IsoTime | null;
        /** A request nobody decided closes itself at this time, 14 days after it was made; null once closed. */
        closesAt: IsoTime | null;
        checkedByName: string | null;
        /** The time of the check, to the microsecond: send it back unchanged as `checked_at` of the approval. */
        checkedAt: IsoTime | null;
        checkNote: string | null;
        /** The checker called the new number by video and the face matched the photo; null before a check. */
        faceMatched: boolean | null;
        /**
         * What the person on the old number said when staff called; null before a call. `does_not_know` stands on a pending
         * request: that call refused the check, and the next one who opens the request must read it first.
         */
        oldNumberAnswer: 'knows' | 'does_not_know' | 'no_answer' | null;
        approvedByName: string | null;
        approvedAt: IsoTime | null;
        completedAt: IsoTime | null;
        evidence: PhoneMoveEvidence[];
    };
    /** This admin checked the move, so the approval is not theirs to give. */
    viewerIsChecker: boolean;
    actions: {
        /**
         * POST, answers JSON { old, new }: both full numbers, for the calls. Each press is written down; show them until the
         * page is left and keep them nowhere. Null once closed. 409 phone_move_account_changed when the account moved on.
         */
        numbers: string | null;
        /** POST (no body): sends the warning to the old number; only while none was sent, null otherwise. 503 phone_move_text_not_sent. */
        warn: string | null;
        /**
         * POST { note, reason, face_matched, old_number_answer }: pending only; null otherwise. `old_number_answer` is
         * knows, does_not_know or no_answer. `face_matched` must be true, except with does_not_know on a move that is no way
         * back: that answer is kept without it, and answers 409 phone_move_owner_does_not_know. There `note` is left out
         * too; it is required (10 to 500) with every other answer, and on a way back with each one.
         */
        check: string | null;
        /**
         * POST { reason, checked_at }: verified only, from approvableAt on, fresh step-up, never the checker; null otherwise.
         * A way back also needs foundation.users.unlock (403 phone_move_needs_unlock).
         * `checked_at` is move.checkedAt as this page got it: 409 phone_move_changed when the request was checked again since.
         */
        approve: string | null;
        /** POST { reason }: pending or verified; null once closed. */
        refuse: string | null;
        back: string;
    };
};

export type DataRequestTypeCode = 'export' | 'correction' | 'deletion';

export type DataRequestStatusCode =
    | 'received'
    | 'in_progress'
    | 'waiting_patient'
    | 'switched_off'
    | 'done'
    | 'refused'
    | 'cancelled';

export type DataRequestOriginCode =
    | 'request'
    | 'consent_withdrawal'
    | 'operations'
    | 'restore';

/** One row of the AD-23 queue (decision 35), sorted by `due_at`. */
export type AdminDataRequestRow = {
    requestId: string;
    personName: string;
    type: DataRequestTypeCode;
    status: DataRequestStatusCode;
    origin: DataRequestOriginCode;
    assignedToName: string | null;
    createdAt: IsoTime;
    dueAt: IsoTime;
    overdue: boolean;
    url: string;
};

/** component `admin/data-rights/index`: AD-23, GET /admin/data-requests (OPS, ADM; DOC and ML see only requests assigned to them). */
export type DataRequestsPageProps = {
    requests: Paginated<AdminDataRequestRow>;
    filters: {
        status: string | null;
        type: string | null;
        overdue: boolean;
        mine: boolean;
    };
    actions: {
        /**
         * POST { person_id, type, reason } (reason 10 to 300): a request for a dependant removed longer
         * ago than the restore window (decision 49), `origin = 'operations'`; null for DOC and ML.
         */
        openForRemoved: string | null;
    };
};

/** component `admin/data-rights/show`: GET /admin/data-requests/{req}. Opening it writes an access_logs row (the details are decrypted). */
export type DataRequestPageProps = {
    request: {
        requestId: string;
        type: DataRequestTypeCode;
        status: DataRequestStatusCode;
        origin: DataRequestOriginCode;
        requester: { name: string; phoneMasked: string };
        person: { personId: string; name: string };
        /** What the patient wrote (a correction), decrypted for this reader; null when none. */
        details: string | null;
        outcome: string | null;
        assignedToName: string | null;
        createdAt: IsoTime;
        dueAt: IsoTime;
        overdue: boolean;
        closedAt: IsoTime | null;
        /**
         * An accepted deletion (CR-28): set exactly while `status` is `switched_off`. `stopped`: why the end is held
         * up, as a sentence and never the raw word.
         */
        switchedOff?: {
            acceptedAt: IsoTime;
            eraseAfter: IsoTime;
            lastNoticeAt: IsoTime | null;
            stopped: { at: IsoTime; reason: string } | null;
        } | null;
        /** An export: the state of its file (decision 30); null for other types. */
        export: {
            status: 'queued' | 'running' | 'ready' | 'failed' | 'expired';
            expiresAt: IsoTime | null;
        } | null;
    };
    /**
     * A correction of a profile field: the person's fields operations may fix through UpdateProfile
     * (decision 32), with the row version; null for other types and for a clinical item (assigned to
     * its doctor). ASSUMPTION (accepted 22 Dec): the upazila is not offered here (the patient fixes the area).
     */
    correction: {
        version: string;
        name: string;
        birthDate: string | null;
        sex: 'female' | 'male' | 'other' | 'unknown';
        preferredLanguage: 'bn' | 'en';
        bloodGroup: string | null;
    } | null;
    /** The statuses this reader may move the request to from here (decision 35). */
    nextStatuses: ('in_progress' | 'waiting_patient' | 'done' | 'refused')[];
    // ASSUMPTION: the accept is an Inertia write through useAdminRun, like every WP-09 write (binding note 10); a
    // refusal (409 erasure_blocked) comes back to this page as a validation error under `acceptDeletion`: the message,
    // then one line per blocking data type (the RuleDataController pattern), so the list is not a page prop.
    actions: {
        /** PATCH { status, note, outcome, correction fields with version }; null once closed. */
        update: string | null;
        /** PATCH { assign: 'me' } on the same route (ASSUMPTION (accepted 22 Dec): the plan names no route of its own); null when assigned to this reader. */
        assignToMe: string | null;
        /**
         * Decision 33, CR-28. POST { typed }: the last 3 digits of `phoneMasked`, or for origin `operations`
         * the last 4 characters of the request id. Admins, fresh step-up, a deletion received or in progress; null
         * otherwise. A refusal comes back under `acceptDeletion`: the message, then one sentence a reason. Optional until F1.
         */
        acceptDeletion?: string | null;
        /** POST { reason } (10 to 300; "no name or number"): admins, fresh step-up, while switched off; null otherwise. Optional until F1. */
        undoAccept?: string | null;
        /** POST { reason } (10 to 300): one more try of a last notice that failed three times, for a deletion after a restore, which nobody can undo; null otherwise. */
        noticeAgain?: string | null;
        /** PATCH { retry_export: true } (ASSUMPTION (accepted 22 Dec): the plan names no route of its own): an export that failed or ended without a file, while the one who asked still may; null otherwise. */
        retryExport: string | null;
        /** PATCH { doctor_of }: the booking or prescription number of a signed paper (plan-WP-19 decision 27). Operations and admins, an open correction; null otherwise. Refusals under `doctor_of`. */
        giveToSigner?: string | null;
        /** GET the record history page (type `data_request`). */
        history: string;
        back: string;
    };
};

export type ConsentAudience = 'patient' | 'doctor' | 'invitee' | 'partner';

export type ConsentPurposeCode =
    | 'terms'
    | 'privacy'
    | 'recording'
    | 'ai_listening'
    | 'improvement'
    | 'offers'
    | 'consult'
    | 'sharing'
    | 'consult_form';

/** One version of a consent text key, both languages (decision 25). */
export type ConsentTextVersionRow = {
    version: number;
    status: 'draft' | 'published' | 'retired';
    publishedAt: IsoTime | null;
    /** GET the edit page of this version (a draft edits; a published or retired version reads). */
    url: string;
};

/** One key and its versions, newest first. */
export type ConsentTextKeyRow = {
    key: string;
    audience: ConsentAudience;
    signupTick: 1 | 2 | null;
    required: boolean;
    purposes: ConsentPurposeCode[];
    versions: ConsentTextVersionRow[];
};

/** component `admin/consent-texts/index`: AD-36, GET /admin/consent-texts (ADM, accounts.consent_texts.publish). */
export type ConsentTextsPageProps = {
    /** Every key of every audience. ASSUMPTION (accepted 22 Dec): a small fixed set, so one list without server pages. */
    keys: ConsentTextKeyRow[];
    actions: {
        /** POST { key, purposes, title, body, reason }: a new draft version of a key, a pair in bn and en. */
        create: string;
    };
};

/** One language of a consent text version. */
export type ConsentTextLanguage = {
    documentId: string;
    /** ETag of this row, like AreaNode.version. Saving the other language leaves it alone; new purposes change both. */
    version: string;
    title: string;
    /** The whole text as stored (1 to 50,000 characters). */
    body: string;
    /**
     * PUT /admin/consent-texts/{doc} { title, body, purposes, reason, version }, `version` from this language; null unless
     * draft. A stale one writes nothing: 409 `stale_write`, and the form's page is visited again with fresh props.
     */
    updateUrl: string | null;
};

/**
 * component `admin/consent-texts/edit`: GET /admin/consent-texts/{key}/{version} (ASSUMPTION (accepted 22 Dec): the plan
 * names the PUT on {doc} and the publish on {key}/{version}, not this GET). One version, both languages.
 */
export type ConsentTextEditPageProps = {
    /** The key of the text. Not `key`: React keeps that name for itself and never hands it to a page. */
    textKey: string;
    /** The version number of the text (1, 2, ...); not the row version. */
    version: number;
    /**
     * The version of the two drafts together, another one after a save of either language; null unless draft. The publish
     * sends it as the field `version`; a stale one publishes nothing (409 `stale_write`, the page is visited again).
     */
    draftVersion: string | null;
    status: 'draft' | 'published' | 'retired';
    audience: ConsentAudience;
    signupTick: 1 | 2 | null;
    required: boolean;
    purposes: ConsentPurposeCode[];
    /** The purposes of the latest earlier version: a later version may add a purpose, never drop one (the version guard). */
    lockedPurposes: ConsentPurposeCode[];
    texts: { bn: ConsentTextLanguage; en: ConsentTextLanguage };
    actions: {
        /** POST /admin/consent-texts/{key}/{version}/publish { reason, version: props.draftVersion }, fresh step-up: a draft whose two languages are written, each with its own title and text; null otherwise. */
        publish: string | null;
        back: string;
    };
};

/** One consent row in the log (decision 28), newest first. */
export type ConsentLogRow = {
    id: string;
    documentKey: string;
    version: number;
    locale: 'bn' | 'en';
    /** A row about one purpose (the AI listening switch) names it; null for a whole-text row. */
    purpose: ConsentPurposeCode | null;
    /** `not_given`: a no by somebody who had never given this text; `withdrawn`: a no after a yes. */
    action: 'given' | 'withdrawn' | 'not_given';
    method:
        | 'in_app_tick'
        | 'caregiver_on_behalf'
        | 'doctor_verbal'
        | 'patient_otp';
    context: string;
    givenByName: string;
    recordedAt: IsoTime;
};

/**
 * component `admin/consent-log`: AD-57 (ADM any person; OPS only with a written reason, decision 28). GET
 * /admin/consent-log is the empty form; the search is a POST that leads to GET /admin/consent-log/searches/{search}, a
 * short-lived server-side id that holds no phone; the key and date filters and the pages are the query of that URL.
 */
export type ConsentLogPageProps = {
    /**
     * The person id of the result and the other filters. ASSUMPTION (accepted 22 Dec): the typed phone is not sent back;
     * the person found by it is shown in `person`. `personId` is null while `person` is.
     */
    filters: {
        personId: string | null;
        key: string | null;
        from: string | null;
        to: string | null;
    };
    /** Every key a consent text has, in name order: the choices of the key filter (it matches a whole key). */
    textKeys: string[];
    /** OPS must write a reason (10 to 300) before the person or any row shows; false for ADM. */
    needsReason: boolean;
    /**
     * Null until a person is found (by exact phone or person id) and, for OPS, a reason given: the same gate as
     * `records`, so a phone never turns into a name without a reason. A search that finds nobody comes back through
     * the shared `errors` in the one no-match sentence of AD-09.
     */
    person: { personId: string; name: string } | null;
    /** Null until a person is found and, for OPS, a reason given. */
    records: Paginated<ConsentLogRow> | null;
    actions: {
        /**
         * POST { phone or person_id, reason }, never a GET: writes the access log row and counts against
         * `patient_lookup`, like AD-09.
         */
        search: string;
    };
};

/** One legal hold (decision 34): on a person or on a consult, exactly one. */
export type LegalHoldRow = {
    holdId: string;
    /** `label`: the person's display name; for a consult, the name of the consult's person. */
    subject: { type: 'person' | 'consult'; id: string; label: string };
    reason: string;
    placedByName: string;
    placedAt: IsoTime;
    releasedByName: string | null;
    releasedAt: IsoTime | null;
    releaseReason: string | null;
    /** Another hold is live on the same person (on them or on a consult of theirs): releasing this one does not free them. */
    otherHoldRemains: boolean;
    /** DELETE { reason }, fresh step-up; null once released. Every active admin is told (lead decision O7). */
    releaseUrl: string | null;
};

/** component `admin/legal-holds`: GET /admin/legal-holds (ADM, foundation.legal_holds.manage), live holds first. */
export type LegalHoldsPageProps = {
    holds: Paginated<LegalHoldRow>;
    actions: {
        /** POST { person_id or consult_id, reason (20 characters or more) }, fresh step-up. */
        place: string;
    };
};

// ---------------------------------------------------------------- Record history (decision 48; lead, step 4)

/** component `admin/history` (roles, staff, rule data, areas, CMS entries; WP-08: data requests, accounts) */
export type RecordHistoryPageProps = {
    subject: {
        type:
            | 'role'
            | 'staff'
            | 'rule_set'
            | 'area'
            | 'cms_entry'
            | 'data_request'
            | 'account'
            | 'video';
        label: string;
    };
    /** Cursor mode, newest first (AuditTrailReader::forModel()). */
    history: Paginated<AuditEntry>;
    actions: { back: string };
};

/** Every WP-09 and WP-08 admin Inertia component and its props: the arbiter for the step-4 wiring tests. */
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
    // WP-08 (plan-WP-08 Files, Web)
    'admin/accounts/lookup': AccountLookupPageProps;
    'admin/accounts/phone-moves': PhoneMovesPageProps;
    'admin/accounts/phone-move': PhoneMovePageProps;
    'admin/data-rights/index': DataRequestsPageProps;
    'admin/data-rights/show': DataRequestPageProps;
    'admin/consent-texts/index': ConsentTextsPageProps;
    'admin/consent-texts/edit': ConsentTextEditPageProps;
    'admin/consent-log': ConsentLogPageProps;
    'admin/legal-holds': LegalHoldsPageProps;
};
