// The props of the Account pages in their smallest valid form (plan-WP-08 group E1), for tests that
// look at one behaviour across several pages: each test spreads what it needs over them. The viewer
// is Rahima (p1), Nusrat (p2) is a dependant they manage. Test files only: no page imports this.
import type {
    AccessLogPageProps,
    AccessLogRow,
    CaregiverLinkPageProps,
    CaregiversPageProps,
    ConsentsPageProps,
    DataRequestRow,
    DataRightsPageProps,
    FamilyMemberPageProps,
    FamilyPageProps,
    InviteAdultPageProps,
    OwnAccountPageProps,
    ProfilePageProps,
    SentInvitationRow,
    SharingPageProps,
} from '@/types/accounts-pages';
import { stepUp, tabs } from './accounts';

export const rahima = { personId: 'p1', name: 'Rahima Begum' };
export const nusrat = { personId: 'p2', name: 'Nusrat Jahan' };

/** An empty list, one page. */
export const noRows = {
    data: [],
    meta: { page: 1, limit: 20, total: 0, last_page: 1 },
    links: {},
};

/** Rows as the server sends a cursor list (Paginated<T>, cursor mode). */
export function cursorPage<T>(data: T[], next: string | null) {
    return {
        data,
        meta: { limit: 20, has_more: next !== null, next_cursor: next },
        links: {},
    };
}

export function dataRequest(over: Partial<DataRequestRow>): DataRequestRow {
    return {
        requestId: 'r1',
        person: rahima,
        type: 'export',
        status: 'received',
        origin: 'request',
        createdAt: '2026-12-10T04:00:00Z',
        dueAt: '2027-01-09T04:00:00Z',
        closedAt: null,
        outcome: null,
        export: null,
        cancelUrl: null,
        downloadUrl: null,
        ...over,
    };
}

export const dataRightsProps: DataRightsPageProps = {
    tabs,
    people: [
        {
            ...rahima,
            removed: false,
            requestUrl: '/app/people/p1/data-requests',
        },
        {
            ...nusrat,
            removed: false,
            requestUrl: '/app/people/p2/data-requests',
        },
    ],
    selectedPersonId: null,
    requests: noRows,
    exportLinkHours: 24,
    exportMaxDownloads: 3,
    stepUp,
    problem: null,
};

export function opening(over: Partial<AccessLogRow>): AccessLogRow {
    return {
        id: 'a1',
        occurredAt: '2026-12-04T14:05:00Z',
        person: rahima,
        viewerLabel: 'Dr. Anwar Hossain',
        viewerRole: 'DOC',
        basis: 'consult',
        reviewedAt: null,
        ...over,
    };
}

export const accessLogProps: AccessLogPageProps = {
    tabs,
    people: [rahima, nusrat],
    filters: { person: null },
    entries: noRows,
};

export const consentsProps: ConsentsPageProps = {
    tabs,
    person: rahima,
    people: [
        { ...rahima, url: '/app/people/p1/consents' },
        { ...nusrat, url: '/app/people/p2/consents' },
    ],
    records: noRows,
    aiListening: true,
    requiredGiven: true,
    optionalGiven: true,
    neverGiven: { required: false, optional: false },
    stepUp,
    problem: null,
    actions: {
        aiListening: '/app/people/p1/ai-listening',
        withdrawOptional: '/app/people/p1/consents/withdraw-optional',
        withdrawRequired: '/app/people/p1/consents/withdraw-required',
        agree: null,
        agreeOptional: null,
        dataRights: '/app/account/data-rights',
    },
};

const areas = {
    districts: [{ id: 'd1', name: 'Barguna' }],
    upazilas: [
        { id: 'u1', districtId: 'd1', name: 'Amtali' },
        { id: 'u2', districtId: 'd1', name: 'Barguna Sadar' },
    ],
};

export const profileProps: ProfilePageProps = {
    tabs,
    person: {
        ...rahima,
        age: 45,
        sex: 'female',
        birthDate: '1981-06-15',
        preferredLanguage: 'bn',
        upazilaId: 'u1',
        bloodGroup: 'B+',
        nidMasked: '*********4321',
        address: 'House 12, Amtali',
        allergies: [],
        conditions: [],
        completenessPct: 100,
        missingFields: [],
    },
    version: 'v-1',
    editable: ['display_name', 'blood_group', 'nid', 'address'],
    areas,
    languages: ['bn', 'en'],
    ownAccountAge: 18,
    stepUp,
    problem: null,
    actions: {
        saveProfile: '/app/account/profile',
        saveIdentity: '/app/people/p1/identity',
        showNid: '/app/people/p1/identity',
        addAllergy: '/app/people/p1/allergies',
        addCondition: '/app/people/p1/conditions',
        changePhone: '/app/settings/security',
    },
};

/** A manager opens a dependant. */
export const memberProps: FamilyMemberPageProps = {
    seenBy: [],
    person: {
        ...nusrat,
        age: 9,
        sex: 'female',
        birthDate: '2017-06-01',
        preferredLanguage: 'bn',
        upazilaId: 'u2',
        bloodGroup: 'A+',
        allergies: [],
        conditions: [],
        nidMasked: '*********1111',
        address: null,
        completenessPct: 100,
        missingFields: [],
    },
    membership: {
        groupId: 'g1',
        groupName: "Rahima's family",
        role: 'dependant',
        relationship: 'daughter',
        joinedAt: '2026-11-02T08:00:00Z',
    },
    version: 'v-3',
    editable: ['display_name', 'birth_date', 'nid', 'address'],
    areas,
    languages: ['bn', 'en'],
    declaration: {
        key: 'dependant_permission',
        version: 3,
        locale: 'en',
        required: true,
        title: 'Permission to manage care',
        body: ['The adult agrees that you manage their care.'],
        isDraft: false,
    },
    stepUp,
    problem: null,
    actions: {
        saveProfile: '/app/people/p2',
        saveIdentity: '/app/people/p2/identity',
        showNid: '/app/people/p2/identity',
        addAllergy: '/app/people/p2/allergies',
        addCondition: '/app/people/p2/conditions',
        sharing: '/app/people/p2/sharing',
        consents: '/app/people/p2/consents',
        ownAccount: null,
        corrections: '/app/account/data-rights?person=p2',
        back: '/app/family',
    },
};

export const waitingInvitation: SentInvitationRow = {
    invitationId: 'i1',
    phoneMasked: '********678',
    relationship: null,
    sentAt: '2026-12-20T04:00:00Z',
    expiresAt: '2026-12-27T04:00:00Z',
    cancelUrl: '/app/family/invitations/i1',
};

export const familyProps: FamilyPageProps = {
    tabs,
    groups: [
        {
            groupId: 'g1',
            name: "Salma's family",
            viewerRole: 'adult',
            canManageDependants: true,
            maxMembers: 6,
            memberCount: 1,
            members: [],
            pendingInvitations: [],
            removed: [],
            lastAdultWithDependants: false,
            actions: { leave: null, addDependant: null, inviteAdult: null },
        },
    ],
    stepUp,
    problem: null,
    actions: {
        create: '/app/family',
        addDependant: null,
        inviteAdult: null,
        invitations: '/app/invitations',
    },
};

export const inviteAdultProps: InviteAdultPageProps = {
    grownDependants: [],
    group: null,
    pending: [],
    issuedCode: null,
    stepUp,
    problem: null,
    actions: { submit: '/app/family/invitations', back: '/app/family' },
};

export const ownAccountProps: OwnAccountPageProps = {
    person: nusrat,
    ownAccountAge: 18,
    waitDays: 0,
    pending: null,
    stepUp,
    problem: null,
    actions: { start: '/app/people/p2/own-account', back: '/app/people/p2' },
};

export const caregiversProps: CaregiversPageProps = {
    tabs,
    given: [],
    pending: [],
    caringFor: [],
    formerCaringFor: [],
    people: [{ ...rahima, inviteUrl: '/app/people/p1/caregivers/new' }],
};

export const caregiverLinkProps: CaregiverLinkPageProps = {
    person: rahima,
    link: null,
    scopesOffered: ['bookings', 'vault_all', 'payments'],
    endPresetsDays: [30, 90],
    document: null,
    issuedCode: null,
    stepUp,
    problem: null,
    actions: {
        submit: '/app/people/p1/caregivers',
        remove: null,
        back: '/app/caregivers',
    },
};

export const sharingProps: SharingPageProps = {
    // The server names the viewer's own person in the sharing and consents tabs.
    tabs: tabs.map((tab) =>
        tab.key === 'sharing'
            ? { ...tab, href: '/app/people/p1/sharing' }
            : tab,
    ),
    person: rahima,
    version: 'v7',
    grantees: [
        { userId: 'u2', name: 'Karim Uddin', scopes: ['bookings', 'profile'] },
    ],
    caregivers: [],
    hidden: [],
    stepUp,
    problem: null,
    actions: { save: '/app/people/p1/sharing', back: '/app/account' },
};
