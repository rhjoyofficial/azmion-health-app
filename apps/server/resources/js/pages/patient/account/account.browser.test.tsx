// plan-WP-08 group E: every patient account page of WP-08 in a real browser (Chromium), as an old
// person on a small cheap phone sees it: 360 px wide, in Bangla with large text (130 %) and in
// English, with long names. Nothing may reach past the right edge (no sideways scroll), and axe
// runs with the contrast rule on real colours in Light and Night. Props satisfy
// types/accounts-pages.d.ts; the pages are the same components the server renders.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import type { PickerPerson } from '@/kit/accounts/person-picker';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import RenewConsent from '@/pages/patient/auth/renew-consent';
import LostNumber from '@/pages/patient/auth/lost-number';
import PatientHome from '@/pages/patient/home';
import { emptyHome } from '@/pages/patient/home-fixtures';
import NumberMoveObject from '@/pages/website/number-move-object';
import type {
    AccessLogPageProps,
    AccountConsentText,
    AccountStepUp,
    AccountTab,
    AddDependantPageProps,
    AreaChoices,
    CaregiverLinkPageProps,
    CaregiversPageProps,
    ConsentRenewPersonPageProps,
    ConsentsPageProps,
    DataRightsPageProps,
    FamilyMemberPageProps,
    FamilyPageProps,
    InvitationsPageProps,
    InviteAdultPageProps,
    LostNumberPageProps,
    OwnAccountPageProps,
    PreferencesPageProps,
    ProfilePageProps,
    SharingPageProps,
} from '@/types/accounts-pages';
import type { ConsentDocument } from '@/types/auth-pages';
import AccessLog from './access-log';
import AddDependant from './add-dependant';
import CaregiverLink from './caregiver-link';
import Caregivers from './caregivers';
import ConsentRenewPerson from './consent-renew-person';
import Consents from './consents';
import DataRights from './data-rights';
import Family from './family';
import FamilyMember from './family-member';
import Invitations from './invitations';
import InviteAdult from './invite-adult';
import OwnAccount from './own-account';
import Preferences from './preferences';
import Profile from './profile';
import Sharing from './sharing';

// ---------------------------------------------------------------- props (accounts-pages.d.ts)

// Long names on purpose: the longest words a card must hold at 360 px with large text.
const me = { personId: 'p1', name: 'মোছাম্মৎ রহিমা খাতুন চৌধুরী' };
const child = { personId: 'p2', name: 'নুসরাত জাহান তাসনিম মীম' };
const elder = { personId: 'p3', name: 'আলহাজ্ব মোহাম্মদ ফরিদ উদ্দিন আহমেদ' };

const tabKeys = [
    'profile',
    'family',
    'caregivers',
    'sharing',
    'access_log',
    'consents',
    'data_rights',
    'preferences',
    'security',
] as const;
const tabs: AccountTab[] = tabKeys.map((key) => ({
    key,
    href: `/app/tab/${key}`,
}));
const stepUp: AccountStepUp = {
    url: '/app/step-up',
    method: 'pin',
    minutes: 10,
};

const areas: AreaChoices = {
    districts: [
        { id: 'd1', name: 'ব্রাহ্মণবাড়িয়া' },
        { id: 'd2', name: 'চাঁপাইনবাবগঞ্জ' },
    ],
    upazilas: [
        { id: 'u1', districtId: 'd1', name: 'ব্রাহ্মণবাড়িয়া সদর' },
        { id: 'u2', districtId: 'd2', name: 'চাঁপাইনবাবগঞ্জ সদর' },
    ],
};

const body = [
    'DRAFT: the lawyer has not signed this text off yet.',
    'ডাক্তারের সঙ্গে কল রেকর্ড করা হয়, এবং এআই সহকারী ডাক্তারের জন্য নোট লেখে। আপনি যেকোনো সময় এআই শোনা বন্ধ করতে পারেন।',
];
const documents: ConsentDocument[] = [
    {
        key: 'signup_required',
        version: 4,
        locale: 'en',
        required: true,
        title: 'শর্ত, গোপনীয়তা, রেকর্ডিং ও এআই নোট',
        body,
        isDraft: true,
    },
    {
        key: 'signup_optional',
        version: 2,
        locale: 'en',
        required: false,
        title: 'সেবা উন্নয়ন ও অফার',
        body,
        isDraft: false,
    },
];
const text = (key: AccountConsentText['key']): AccountConsentText => ({
    key,
    version: 3,
    locale: 'en',
    required: true,
    title: 'প্রাপ্তবয়স্কের সেবা দেখাশোনার অনুমতি',
    body,
    isDraft: true,
});

const page1 = { page: 1, limit: 20, total: 2, last_page: 1 };
const noLinks = { first: null, last: null, prev: null, next: null };

const profile: ProfilePageProps = {
    tabs,
    person: {
        ...me,
        age: 67,
        sex: 'female',
        birthDate: '1959-03-09',
        preferredLanguage: 'bn',
        upazilaId: 'u1',
        bloodGroup: null,
        allergies: [
            {
                id: 'a1',
                substance: 'পেনিসিলিন জাতীয় সব অ্যান্টিবায়োটিক',
                genericName: 'Amoxicillin + Clavulanic acid',
                reaction: 'সারা শরীরে লাল দানা ওঠে এবং শ্বাস নিতে কষ্ট হয়',
                severity: 'severe',
                source: 'patient',
                updateUrl: '/app/allergies/a1',
                removeUrl: '/app/allergies/a1',
            },
            {
                id: 'a2',
                substance: 'চিনাবাদাম',
                genericName: null,
                reaction: null,
                severity: 'unknown',
                source: 'doctor',
                updateUrl: null,
                removeUrl: null,
            },
        ],
        conditions: [
            {
                id: 'c1',
                condition: 'টাইপ ২ ডায়াবেটিস ও উচ্চ রক্তচাপ',
                onsetDate: '2011-05-20',
                status: 'active',
                source: 'import',
                updateUrl: null,
                removeUrl: null,
            },
        ],
        nidMasked: '*************4321',
        address: 'বাড়ি ১২, সড়ক ৩, কলেজ পাড়া, ব্রাহ্মণবাড়িয়া সদর',
        completenessPct: 66,
        missingFields: ['blood_group', 'area'],
    },
    version: 'v-1',
    editable: [
        'display_name',
        'birth_date',
        'sex',
        'preferred_language',
        'upazila_id',
        'blood_group',
        'allergies',
        'conditions',
        'nid',
        'address',
    ],
    areas,
    languages: ['bn', 'en'],
    ownAccountAge: 16,
    stepUp,
    problem: { code: 'cooloff_active', minutes: 1380 },
    actions: {
        saveProfile: '/app/account',
        saveIdentity: '/app/account/identity',
        showNid: '/app/people/p1/identity',
        addAllergy: '/app/people/p1/allergies',
        addCondition: '/app/people/p1/conditions',
        changePhone: '/app/settings/security',
    },
};

const member: FamilyMemberPageProps = {
    person: {
        ...child,
        age: 16,
        sex: 'female',
        birthDate: '2010-06-01',
        preferredLanguage: 'bn',
        upazilaId: 'u2',
        bloodGroup: 'AB+',
        allergies: [],
        conditions: [],
        nidMasked: null,
        address: null,
        completenessPct: 100,
        missingFields: [],
    },
    membership: {
        groupId: 'g1',
        groupName: 'মোছাম্মৎ রহিমা খাতুন চৌধুরীর পরিবার',
        role: 'dependant',
        relationship: 'grandchild',
        joinedAt: '2026-11-02T08:00:00Z',
    },
    version: 'v-3',
    editable: profile.editable,
    areas,
    languages: ['bn', 'en'],
    declaration: text('dependant_permission'),
    stepUp,
    problem: null,
    actions: {
        saveProfile: '/app/people/p2',
        saveIdentity: '/app/people/p2/identity',
        showNid: null,
        addAllergy: '/app/people/p2/allergies',
        addCondition: '/app/people/p2/conditions',
        sharing: '/app/people/p2/sharing',
        consents: '/app/people/p2/consents',
        ownAccount: '/app/people/p2/own-account',
        corrections: null,
        back: '/app/family',
    },
};

const preferences: PreferencesPageProps = {
    tabs,
    actions: { save: '/app/account/preferences' },
};

const family: FamilyPageProps = {
    tabs,
    groups: [
        {
            groupId: 'g1',
            name: 'মোছাম্মৎ রহিমা খাতুন চৌধুরীর পরিবার',
            viewerRole: 'holder',
            canManageDependants: true,
            maxMembers: 6,
            memberCount: 4,
            members: [
                {
                    memberId: 'm1',
                    personId: me.personId,
                    name: me.name,
                    role: 'holder',
                    relationship: null,
                    joinedAt: '2026-11-02T08:00:00Z',
                    isMe: true,
                    consentNeeded: false,
                    ownAccountOffered: false,
                    url: null,
                    consentUrl: null,
                    removeUrl: null,
                    makeHolderUrl: null,
                },
                {
                    memberId: 'm2',
                    personId: child.personId,
                    name: child.name,
                    role: 'dependant',
                    relationship: 'grandchild',
                    joinedAt: '2026-11-03T08:00:00Z',
                    isMe: false,
                    consentNeeded: true,
                    ownAccountOffered: true,
                    url: '/app/people/p2',
                    consentUrl: '/app/people/p2/consents/renew',
                    removeUrl: '/app/family/g1/members/m2',
                    makeHolderUrl: null,
                },
                {
                    memberId: 'm3',
                    personId: elder.personId,
                    name: elder.name,
                    role: 'adult',
                    relationship: 'spouse',
                    joinedAt: '2026-11-04T08:00:00Z',
                    isMe: false,
                    consentNeeded: false,
                    ownAccountOffered: false,
                    url: '/app/people/p3',
                    consentUrl: null,
                    removeUrl: '/app/family/g1/members/m3',
                    makeHolderUrl: '/app/family/g1/holder',
                },
            ],
            pendingInvitations: [
                {
                    invitationId: 'i1',
                    phoneMasked: '********678',
                    relationship: 'sibling',
                    sentAt: '2026-12-20T08:00:00Z',
                    expiresAt: '2026-12-27T08:00:00Z',
                    cancelUrl: '/app/family/invitations/i1',
                },
            ],
            removed: [
                {
                    personId: 'p9',
                    name: 'মোহাম্মদ আব্দুল্লাহ আল মামুন',
                    removedAt: '2026-12-15T08:00:00Z',
                    restoreUntil: '2027-01-14',
                    restoreUrl: '/app/family/g1/removed/p9/restore',
                },
            ],
            lastAdultWithDependants: false,
            actions: {
                leave: '/app/family/g1/members/m1',
                addDependant: '/app/family/g1/dependants/new',
                inviteAdult: '/app/family/invite',
            },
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

const addDependant: AddDependantPageProps = {
    group: { groupId: 'g1', name: 'মোছাম্মৎ রহিমা খাতুন চৌধুরীর পরিবার' },
    ownAccountAge: 16,
    areas,
    languages: ['bn', 'en'],
    documents,
    declaration: text('dependant_permission'),
    actions: { submit: '/app/family/g1/dependants', back: '/app/family' },
};

const inviteAdult: InviteAdultPageProps = {
    group: { groupId: 'g1', name: 'মোছাম্মৎ রহিমা খাতুন চৌধুরীর পরিবার' },
    pending: family.groups[0]?.pendingInvitations ?? [],
    issuedCode: '481205',
    stepUp,
    problem: null,
    actions: { submit: '/app/family/invite', back: '/app/family' },
};

const invitations: InvitationsPageProps = {
    stay: null,
    invitations: [
        {
            invitationId: 'i1',
            kind: 'family_adult',
            expiresAt: '2026-12-27T08:00:00Z',
            acceptFrom: null,
            codeLength: 6,
            documents: [text('family_membership')],
            turnsOnTwoStep: false,
            acceptUrl: '/app/invitations/i1/accept',
            declineUrl: '/app/invitations/i1/decline',
        },
        {
            invitationId: 'i2',
            kind: 'caregiver',
            expiresAt: '2026-12-27T08:00:00Z',
            acceptFrom: null,
            codeLength: 6,
            documents: [],
            turnsOnTwoStep: true,
            acceptUrl: '/app/invitations/i2/accept',
            declineUrl: '/app/invitations/i2/decline',
        },
        {
            invitationId: 'i3',
            kind: 'own_account',
            expiresAt: '2026-12-27T08:00:00Z',
            acceptFrom: null,
            codeLength: null,
            documents: [
                {
                    ...text('signup_required'),
                    title: documents[0]?.title ?? '',
                },
            ],
            turnsOnTwoStep: false,
            acceptUrl: '/app/invitations/i3/accept',
            declineUrl: '/app/invitations/i3/decline',
        },
    ],
    actions: { back: '/app/family' },
};

const ownAccount: OwnAccountPageProps = {
    person: child,
    ownAccountAge: 16,
    waitDays: 0,
    pending: {
        invitationId: 'i5',
        phoneMasked: '********678',
        startedBy: elder.name,
        startedAt: '2026-12-20T08:00:00Z',
        acceptFrom: null,
        expiresAt: '2026-12-27T08:00:00Z',
        cancelUrl: '/app/invitations/i5',
    },
    stepUp,
    problem: null,
    actions: { start: null, back: '/app/people/p2' },
};

const allScopes = [
    'bookings',
    'consults',
    'consult_on_behalf',
    'prescriptions',
    'vault_all',
    'payments',
    'act_for',
    'recordings',
] as const;

const caregivers: CaregiversPageProps = {
    tabs,
    given: [
        {
            linkId: 'l1',
            person: me,
            caregiverName: elder.name,
            scopes: [...allScopes],
            formClosed: true,
            validUntil: '2027-06-30T18:00:00Z',
            acceptedAt: '2026-12-01T08:00:00Z',
            url: '/app/caregiver-links/l1',
            removeUrl: '/app/caregiver-links/l1',
        },
    ],
    pending: [
        {
            invitationId: 'i7',
            person: child,
            phoneMasked: '********678',
            scopes: ['bookings', 'consults'],
            linkValidUntil: null,
            expiresAt: '2026-12-27T08:00:00Z',
            cancelUrl: '/app/invitations/i7',
        },
    ],
    caringFor: [
        {
            linkId: 'l2',
            person: elder,
            scopes: [...allScopes],
            formClosed: true,
            validUntil: null,
            personUrl: '/app/people/p3',
            removeUrl: '/app/caregiver-links/l2',
        },
    ],
    formerCaringFor: [
        {
            linkId: 'l8',
            relationship: 'grandparent',
            removeUrl: '/app/caregiver-links/l8',
        },
    ],
    people: [
        { ...me, inviteUrl: '/app/people/p1/caregivers/new' },
        { ...child, inviteUrl: '/app/people/p2/caregivers/new' },
    ],
};

const caregiverLink: CaregiverLinkPageProps = {
    person: me,
    link: null,
    scopesOffered: [...allScopes],
    endPresetsDays: [30, 90, 180, 365],
    document: text('caregiver_link'),
    issuedCode: '481205',
    stepUp,
    problem: null,
    actions: {
        submit: '/app/people/p1/caregivers',
        remove: null,
        back: '/app/caregivers',
    },
};

const sharing: SharingPageProps = {
    tabs,
    person: me,
    version: 's-1',
    grantees: [
        {
            userId: 'u9',
            name: elder.name,
            scopes: ['profile', 'bookings', 'prescriptions'],
        },
    ],
    caregivers: [
        {
            linkId: 'l1',
            name: elder.name,
            scopes: [...allScopes],
            validUntil: '2027-06-30T18:00:00Z',
            url: '/app/caregiver-links/l1',
        },
    ],
    hidden: [
        {
            ruleId: 'h1',
            itemType: 'prescription',
            itemId: 'rx1',
            hiddenFrom: { id: 'u9', name: elder.name },
            hiddenAt: '2026-12-10T08:00:00Z',
            unhideUrl: '/app/hidden/h1',
        },
        {
            ruleId: 'h2',
            itemType: 'vault_item',
            itemId: 'v1',
            hiddenFrom: null,
            hiddenAt: '2026-12-11T08:00:00Z',
            unhideUrl: '/app/hidden/h2',
        },
    ],
    stepUp,
    problem: null,
    actions: { save: '/app/people/p1/sharing', back: '/app/account' },
};

const accessLog: AccessLogPageProps = {
    tabs,
    people: [me, child],
    filters: { person: null },
    entries: {
        data: [
            {
                id: 'e1',
                occurredAt: '2026-12-20T14:05:00Z',
                person: me,
                viewerLabel: 'ডা. মোহাম্মদ আনিসুর রহমান খান',
                viewerRole: 'DOC',
                basis: 'consult',
                reviewedAt: null,
            },
            {
                id: 'e2',
                occurredAt: '2026-12-19T03:15:00Z',
                person: child,
                viewerLabel: 'Support 4821',
                viewerRole: 'OPS',
                basis: 'emergency',
                reviewedAt: '2026-12-19T09:00:00Z',
            },
        ],
        meta: page1,
        links: noLinks,
    },
};

const consents: ConsentsPageProps = {
    tabs,
    person: me,
    people: [
        { ...me, url: '/app/people/p1/consents' },
        { ...child, url: '/app/people/p2/consents' },
    ],
    records: {
        data: [
            {
                id: 'c1',
                documentKey: 'signup_required',
                version: 3,
                locale: 'bn',
                purposes: ['terms', 'privacy', 'recording', 'ai_listening'],
                purpose: null,
                action: 'given',
                method: 'in_app_tick',
                context: 'signup',
                givenBy: { kind: 'self', name: me.name },
                recordedAt: '2026-12-04T14:05:00Z',
                textUrl: '/app/consent-texts/d1',
            },
            {
                id: 'c2',
                documentKey: 'signup_required',
                version: 3,
                locale: 'bn',
                purposes: ['terms', 'privacy', 'recording', 'ai_listening'],
                purpose: 'ai_listening',
                action: 'withdrawn',
                method: 'caregiver_on_behalf',
                context: 'settings',
                givenBy: { kind: 'caregiver', name: elder.name },
                recordedAt: '2026-12-10T14:05:00Z',
                textUrl: '/app/consent-texts/d1',
            },
        ],
        meta: page1,
        links: noLinks,
    },
    aiListening: false,
    requiredGiven: true,
    optionalGiven: true,
    neverGiven: { required: false, optional: false },
    stepUp,
    problem: null,
    actions: {
        aiListening: '/app/people/p1/ai-listening',
        withdrawOptional: '/app/people/p1/consents/optional/withdraw',
        withdrawRequired: '/app/people/p1/consents/required/withdraw',
        agree: null,
        agreeOptional: null,
        dataRights: '/app/account/data-rights',
    },
};

const consentRenewPerson: ConsentRenewPersonPageProps = {
    person: child,
    own: false,
    documents: documents.map((document) => ({
        ...document,
        changes: ['রেকর্ডিং এখন ৯০ দিন রাখা হয়।'],
    })),
    aiListeningOff: true,
    problem: null,
    actions: { submit: '/app/people/p2/consents/renew', back: '/app/family' },
};

const dataRights: DataRightsPageProps = {
    tabs,
    people: [
        { ...me, removed: false, requestUrl: '/app/people/p1/data-requests' },
        {
            ...child,
            removed: false,
            requestUrl: '/app/people/p2/data-requests',
        },
        {
            personId: 'p9',
            name: 'মোহাম্মদ আব্দুল্লাহ আল মামুন',
            removed: true,
            requestUrl: '/app/people/p9/data-requests',
        },
    ],
    requests: {
        data: [
            {
                requestId: 'r1',
                person: me,
                type: 'export',
                status: 'done',
                origin: 'request',
                createdAt: '2026-12-18T08:00:00Z',
                dueAt: '2027-01-17T08:00:00Z',
                closedAt: '2026-12-18T09:00:00Z',
                outcome: null,
                export: {
                    status: 'ready',
                    expiresAt: '2026-12-21T09:00:00Z',
                    downloadsLeft: 3,
                },
                cancelUrl: null,
                downloadUrl: '/app/data-requests/r1/download',
            },
            {
                requestId: 'r2',
                person: me,
                type: 'deletion',
                status: 'in_progress',
                origin: 'consent_withdrawal',
                createdAt: '2026-12-19T08:00:00Z',
                dueAt: '2027-01-18T08:00:00Z',
                closedAt: null,
                outcome: null,
                export: null,
                cancelUrl: '/app/data-requests/r2/cancel',
                downloadUrl: null,
            },
            {
                requestId: 'r3',
                person: child,
                type: 'correction',
                status: 'refused',
                origin: 'request',
                createdAt: '2026-12-10T08:00:00Z',
                dueAt: '2027-01-09T08:00:00Z',
                closedAt: '2026-12-12T08:00:00Z',
                outcome:
                    'ডাক্তারের লেখা রোগ নির্ণয় বদলানো যায় না; একটি সংশোধনী নোট যোগ করা হয়েছে।',
                export: null,
                cancelUrl: null,
                downloadUrl: null,
            },
        ],
        meta: page1,
        links: noLinks,
    },
    exportLinkHours: 72,
    selectedPersonId: null,
    exportMaxDownloads: 3,
    stepUp,
    problem: null,
};

const lostNumber = (
    step: LostNumberPageProps['step'],
): LostNumberPageProps => ({
    step,
    newPhoneMasked: step === 'number' ? null : '********678',
    codeLength: 6,
    resendAfterSeconds: 60,
    maxUploadMb: 10,
    evidenceKinds: ['nid_photo', 'birth_certificate'],
    problem: null,
    devMessagesUrl: null,
    actions: {
        sendCode: '/app/lost-number/code',
        verifyCode: '/app/lost-number/verify',
        submit: '/app/lost-number',
        changeNumber: '/app/lost-number/change',
        signIn: '/app/sign-in',
    },
});

const pickerPeople: PickerPerson[] = [
    {
        ...me,
        kind: 'self',
        relationship: null,
        consentNeeded: false,
        consentUrl: null,
        pickUrl: '/app/pick/p1',
    },
    {
        ...child,
        kind: 'dependant',
        relationship: 'grandchild',
        consentNeeded: true,
        consentUrl: '/app/people/p2/consents/renew',
        pickUrl: '/app/pick/p2',
    },
];

// ---------------------------------------------------------------- the pages

type Shot = {
    name: string;
    render: () => ReactElement;
    /** Signed-in pages get the user; the picked person shows the acting-for bar. */
    guest?: boolean;
};

const shots: Shot[] = [
    { name: 'profile', render: () => <Profile {...profile} /> },
    { name: 'family-member', render: () => <FamilyMember {...member} /> },
    { name: 'preferences', render: () => <Preferences {...preferences} /> },
    { name: 'family', render: () => <Family {...family} /> },
    {
        name: 'family (empty)',
        render: () => (
            <Family
                {...family}
                groups={[]}
                actions={{
                    ...family.actions,
                    addDependant: '/app/family/dependants/new',
                    inviteAdult: '/app/family/invite',
                }}
            />
        ),
    },
    { name: 'add-dependant', render: () => <AddDependant {...addDependant} /> },
    { name: 'invite-adult', render: () => <InviteAdult {...inviteAdult} /> },
    { name: 'invitations', render: () => <Invitations {...invitations} /> },
    { name: 'own-account', render: () => <OwnAccount {...ownAccount} /> },
    { name: 'caregivers', render: () => <Caregivers {...caregivers} /> },
    {
        name: 'caregiver-link',
        render: () => <CaregiverLink {...caregiverLink} />,
    },
    { name: 'sharing', render: () => <Sharing {...sharing} /> },
    { name: 'access-log', render: () => <AccessLog {...accessLog} /> },
    { name: 'consents', render: () => <Consents {...consents} /> },
    {
        name: 'consent-renew-person',
        render: () => <ConsentRenewPerson {...consentRenewPerson} />,
    },
    ...([true, false] as const).map((own) => ({
        name: `the optional consent alone (${own ? 'own' : 'of a dependant'})`,
        render: () => (
            <ConsentRenewPerson
                {...consentRenewPerson}
                person={own ? me : child}
                own={own}
                aiListeningOff={false}
                documents={consentRenewPerson.documents
                    .slice(0, 1)
                    .map((document) => ({
                        ...document,
                        key: 'signup_optional',
                        required: false,
                        changes: [],
                    }))}
            />
        ),
    })),
    {
        name: 'access-log (a row without a name)',
        render: () => (
            <AccessLog
                {...accessLog}
                entries={{
                    ...accessLog.entries,
                    data: accessLog.entries.data.map((entry) => ({
                        ...entry,
                        viewerLabel: null,
                    })),
                }}
            />
        ),
    },
    { name: 'data-rights', render: () => <DataRights {...dataRights} /> },
    {
        name: 'data-rights (a request support opened)',
        render: () => (
            <DataRights
                {...dataRights}
                requests={{
                    ...dataRights.requests,
                    data: dataRights.requests.data
                        .slice(1, 2)
                        .map((request) => ({
                            ...request,
                            type: 'export',
                            origin: 'operations',
                            cancelUrl: null,
                        })),
                }}
            />
        ),
    },
    {
        name: 'home with the picker',
        render: () => (
            <PatientHome
                {...{
                    ...emptyHome,
                    picker: {
                        people: pickerPeople,
                        currentId: 'p2',
                        addUrl: '/app/family',
                    },
                }}
            />
        ),
    },
    {
        name: 'renew-consent',
        guest: true,
        render: () => (
            <RenewConsent
                {...{
                    documents: consentRenewPerson.documents,
                    dataRightsUrl: '/app/account/data-rights',
                    problem: null,
                    actions: { submit: '/app/consent/renew' },
                    aiListeningOff: true,
                    links: {
                        consentHistory: '/app/people/p1/consents',
                        devices: '/app/settings/security',
                        signOut: '/app/sign-out',
                    },
                    dependantsDue: [
                        {
                            ...child,
                            consentUrl: '/app/people/p2/consents/renew',
                        },
                    ],
                }}
            />
        ),
    },
    ...(['number', 'code', 'form', 'done'] as const).map((step) => ({
        name: `lost-number (${step})`,
        guest: true,
        render: () => <LostNumber {...lostNumber(step)} />,
    })),
    ...(
        [
            ['confirm', false],
            ['confirm', true],
            ['done', false],
            ['noted', true],
            ['moved', false],
            ['moved', true],
            ['invalid', false],
        ] as const
    ).map(([state, returns]) => ({
        name: `number-move-object (${state}${returns ? ', way back' : ''})`,
        guest: true,
        render: () => (
            <NumberMoveObject
                state={state}
                returns={returns}
                actions={{
                    confirm:
                        state === 'confirm' ? '/phone-move/object/t' : null,
                    home: '/',
                }}
            />
        ),
    })),
];

function shared(shot: Shot): Record<string, unknown> {
    return shot.guest
        ? {}
        : {
              auth: { user: { id: 'u1', name: me.name }, permissions: [] },
              // The acting-for bar is on every signed-in page while a person is picked.
              pickedPerson: { ...child, backUrl: '/app/pick/p1' },
          };
}

/** Every element that reaches past the right edge, unless it sits in its own sideways scroller. */
function pastTheEdge(): string[] {
    const edge = document.documentElement.clientWidth + 0.5;
    const inScroller = (element: HTMLElement) => {
        for (
            let parent = element.parentElement;
            parent && parent !== document.body;
            parent = parent.parentElement
        ) {
            const overflow = getComputedStyle(parent).overflowX;

            if (overflow === 'auto' || overflow === 'scroll') {
                return parent.getBoundingClientRect().right <= edge;
            }
        }

        return false;
    };
    const past = [...document.body.querySelectorAll<HTMLElement>('*')].filter(
        (element) =>
            element.getBoundingClientRect().right > edge &&
            !inScroller(element),
    );

    return past
        .filter(
            (element) =>
                !past.some(
                    (other) => other !== element && element.contains(other),
                ),
        )
        .map(
            (element) =>
                `${element.tagName.toLowerCase()} "${element.textContent?.slice(0, 40) ?? ''}" right=${Math.round(element.getBoundingClientRect().right)}`,
        );
}

describe('WP-08 patient account pages on a small phone', () => {
    it.each(shots)(
        '$name fits 360 px in Bangla with large text (130 %)',
        async (shot) => {
            await page.viewport(360, 800);
            await renderKitPage(shot.render(), {
                locale: 'bn',
                largeText: true,
                props: shared(shot),
            });

            expect(pastTheEdge()).toEqual([]);
            expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(
                360,
            );
        },
    );

    it.each(shots)('$name fits 360 px in English', async (shot) => {
        await page.viewport(360, 800);
        await renderKitPage(shot.render(), {
            locale: 'en',
            props: shared(shot),
        });

        expect(pastTheEdge()).toEqual([]);
        expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(360);
    });

    it.each(shots)(
        '$name passes axe with real colours: Bangla in Night, English in Light',
        async (shot) => {
            await page.viewport(360, 800);

            const night = await renderKitPage(shot.render(), {
                locale: 'bn',
                theme: 'dark',
                props: shared(shot),
            });

            await expectNoAxeViolationsAll();
            night.unmount();

            await renderKitPage(shot.render(), {
                locale: 'en',
                theme: 'light',
                props: shared(shot),
            });
            await expectNoAxeViolationsAll();
        },
    );

    // The row of tabs is wider than a phone: it scrolls sideways, and the open tab must be in view.
    it.each(
        (
            [
                ['family', () => <Family {...family} />],
                ['access-log', () => <AccessLog {...accessLog} />],
                ['consents', () => <Consents {...consents} />],
                ['data-rights', () => <DataRights {...dataRights} />],
                ['preferences', () => <Preferences {...preferences} />],
            ] as const
        ).flatMap(([name, render]) =>
            (['bn', 'en'] as const).map((locale) => ({ name, render, locale })),
        ),
    )(
        '$name shows its open tab whole in the tab row, large text, $locale',
        async ({ render, locale }) => {
            await page.viewport(360, 800);
            await renderKitPage(render(), {
                locale,
                largeText: true,
                props: { auth: { user: { id: 'u1', name: me.name } } },
            });

            const open = document.querySelector<HTMLElement>(
                'main nav [aria-current="page"]',
            );
            const row = open?.closest('ul');

            expect(open).not.toBeNull();

            // Large text and the web font come after the first paint, and widen every tab.
            await expect
                .poll(
                    () =>
                        open!.getBoundingClientRect().right -
                        row!.getBoundingClientRect().right,
                )
                .toBeLessThanOrEqual(0.5);

            const tab = open!.getBoundingClientRect();
            const frame = row!.getBoundingClientRect();

            expect(tab.left).toBeGreaterThanOrEqual(frame.left - 0.5);
            expect(tab.right).toBeLessThanOrEqual(frame.right + 0.5);
            // Nothing of a tab is cut: not above, not below, and every other tab can be scrolled to.
            expect(tab.top).toBeGreaterThanOrEqual(frame.top - 0.5);
            expect(tab.bottom).toBeLessThanOrEqual(frame.bottom + 0.5);
            expect(getComputedStyle(row!).overflowX).toBe('auto');
            expect(row!.scrollHeight).toBeLessThanOrEqual(row!.clientHeight);
        },
    );
});
