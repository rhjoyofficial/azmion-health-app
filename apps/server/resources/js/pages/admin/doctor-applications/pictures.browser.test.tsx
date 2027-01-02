// The pages of WP-11 group B in a real browser: every rule of axe with the contrast on, nothing past the right edge, and a
// picture of each at 1440 and 390, in Bangla and English, Light and Night. There is no Figma frame to compare with yet. The
// pictures go to node_modules/.cache/dorodi-evidence (the folder of WP-11 is not in kit/test/browser-commands.ts).
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import {
    sampleCredential,
    sampleFile,
    sampleIdentity,
    sampleReview,
} from '@/kit/doctors/review-fixtures';
import { adminShared, pageOf } from '@/kit/test/admin-fixtures';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import type {
    DoctorApplicationPageProps,
    DoctorApplicationsPageProps,
    DoctorCredentialsTab,
    DoctorHistoryTab,
    DoctorProfileTab,
    DoctorShowPageProps,
    DocumentTypeRow,
    DocumentTypesPageProps,
} from '@/types/doctors-pages';
import DoctorDocumentTypes from '../doctor-document-types/index';
import DoctorShow from '../doctors/show';
import DoctorApplicationsIndex from './index';
import DoctorApplicationShow from './show';

const list: DoctorApplicationsPageProps = {
    tab: 'applications',
    tabs: (
        [
            'applications',
            'renewals',
            'profile_changes',
            'documents_missing',
        ] as const
    ).map((key, index) => ({
        key,
        count: index + 1,
        url: `/admin/doctor-applications?tab=${key}`,
    })),
    applications: pageOf([
        {
            name: 'Karim Uddin (Sample)',
            status: 'applied',
            specialities: [{ bn: 'সাধারণ চিকিৎসা', en: 'General practice' }],
            submittedAt: '2026-12-20T06:00:00Z',
            reviewerName: null,
            hasNumberClash: true,
            showUrl: '/admin/doctor-applications/d-1',
        },
    ]) as DoctorApplicationsPageProps['applications'],
    renewals: null,
    profileChanges: null,
    documentsMissing: null,
    filters: {
        status: null,
        speciality: null,
        waitingSince: null,
        numberClash: null,
    },
    specialities: [],
};

const lists: Record<string, Partial<DoctorApplicationsPageProps>> = {
    applications: {},
    renewals: {
        tab: 'renewals',
        applications: null,
        renewals: pageOf([
            {
                doctorName: 'Nadia Rahman (Sample)',
                typeName: {
                    bn: 'বিএমডিসি রেজিস্ট্রেশন',
                    en: 'BMDC registration',
                },
                uploadedAt: '2026-12-20T06:00:00Z',
                currentExpiresOn: '2027-01-05',
                daysUntilTimesLost: 0,
                showUrl: '/admin/doctors/d-2?tab=credentials',
            },
        ]) as DoctorApplicationsPageProps['renewals'],
    },
    profile_changes: {
        tab: 'profile_changes',
        applications: null,
        profileChanges: pageOf([
            {
                doctorName: 'Nadia Rahman (Sample)',
                changes: ['bio', 'photo'],
                submittedAt: '2026-12-20T06:00:00Z',
                showUrl: '/admin/doctors/d-2?tab=profile',
            },
        ]) as DoctorApplicationsPageProps['profileChanges'],
    },
    documents_missing: {
        tab: 'documents_missing',
        applications: null,
        documentsMissing: pageOf([
            {
                doctorName: 'Nadia Rahman (Sample)',
                missing: [{ bn: 'এনআইডি', en: 'NID' }],
                showUrl: '/admin/doctors/d-2?tab=credentials',
            },
        ]) as DoctorApplicationsPageProps['documentsMissing'],
    },
};

function application(
    over: Partial<DoctorApplicationPageProps> = {},
): DoctorApplicationPageProps {
    return {
        version: 'W/"1"',
        status: 'under_review',
        submittedAt: '2026-12-20T06:00:00Z',
        reviewerName: 'Sample Reviewer',
        hasNumberClash: false,
        applicant: {
            fullName: 'Karim Uddin (Sample)',
            title: 'Dr.',
            bmdcNumber: 'SAMPLE-1042',
            sex: 'male',
            languages: ['bn', 'en'],
            bioBn: null,
            bioEn: null,
            photoUrl: null,
            isSample: true,
        },
        qualifications: sampleIdentity.qualifications,
        specialities: sampleIdentity.specialities,
        credentials: [sampleCredential()],
        missingDocuments: [],
        isConsentCurrent: true,
        checklist: [
            { key: 'k1', text: 'The number is in the BMDC register' },
            { key: 'k2', text: 'The photo shows the same person' },
        ],
        reviews: [sampleReview],
        secondApproval: null,
        isOwnApplication: false,
        retention: null,
        actions: {
            startReview: null,
            decide: {
                url: '/admin/doctor-applications/d-1/decision',
                stepUp: true,
            },
            resetSecondStep: null,
            back: '/admin/doctor-applications',
        },
        ...over,
    };
}

const NAME = 'Karim Uddin (Sample)';

const profile: DoctorProfileTab = {
    sex: 'male',
    languages: ['bn', 'en'],
    bioBn: 'আগের পরিচিতি',
    bioEn: 'The old text',
    photoUrl: null,
    qualifications: sampleIdentity.qualifications,
    specialities: sampleIdentity.specialities,
    pendingChange: null,
    choices: {
        sexes: ['female', 'male', 'other'],
        languages: ['bn', 'en'],
        specialities: [
            { id: 's-1', name: { bn: 'সাধারণ চিকিৎসা', en: 'General practice' } },
            { id: 's-3', name: { bn: 'চর্ম রোগ', en: 'Skin' } },
        ],
        maxSpecialities: 2,
    },
    actions: {
        saveIdentity: '/admin/doctors/d-1/identity',
        saveSpecialities: '/admin/doctors/d-1/specialities',
        correctBmdc: { url: '/admin/doctors/d-1/bmdc', stepUp: true },
    },
};
const pendingChange: DoctorProfileTab['pendingChange'] = {
    bioBn: null,
    bioEn: 'The new text',
    photoUrl: null,
    submittedAt: '2026-12-20T06:00:00Z',
    decideUrl: '/admin/doctors/d-1/profile-change/decision',
};
const credentials: DoctorCredentialsTab = {
    afterEnd: null,
    older: null,
    credentials: [
        {
            ...sampleCredential({ isRenewal: true }),
            version: 'W/"c1"',
            decide: {
                url: '/admin/doctors/d-1/credentials/c-1/decision',
                stepUp: true,
            },
            correctDates: null,
        },
        {
            ...sampleCredential({
                id: 'c-2',
                status: 'verified',
                checkNote: 'Seen in the register',
            }),
            version: 'W/"c2"',
            decide: null,
            correctDates: null,
        },
    ],
    missingDocuments: [
        { typeCode: 'nid', typeName: { bn: 'এনআইডি', en: 'NID' } },
    ],
};
const history: DoctorHistoryTab = {
    statuses: [
        {
            from: 'approved',
            to: 'suspended',
            at: '2026-12-22T06:00:00Z',
            by: 'Sample Lead',
            reason: 'Two complaints',
        },
        {
            from: 'under_review',
            to: 'approved',
            at: '2026-12-10T06:00:00Z',
            by: 'Sample Reviewer',
            reason: null,
        },
    ],
    reviews: [sampleReview],
    audit: {
        data: [
            {
                id: 'a-1',
                occurred_at: '2026-12-22T06:00:00Z',
                action: 'doctor.status_changed',
                actor: { kind: 'user', label: 'Sample Lead', role: 'ADM' },
                acting_for: null,
                reason: 'Two complaints',
                changes: [
                    {
                        field: 'status',
                        kind: 'clear',
                        before: 'approved',
                        after: 'suspended',
                    },
                ],
            },
        ],
        meta: { limit: 20, next_cursor: null, has_more: false },
    } as unknown as DoctorHistoryTab['audit'],
};

function doctor(over: Partial<DoctorShowPageProps> = {}): DoctorShowPageProps {
    const tab = over.tab ?? 'profile';

    return {
        version: 'W/"1"',
        doctor: {
            name: NAME,
            title: 'Dr.',
            bmdcNumber: 'SAMPLE-1042',
            status: 'approved',
            isHidden: false,
            isBookable: true,
            credentialsValidUntil: '2031-01-09',
            approvedAt: '2026-12-10T06:00:00Z',
            approvedBy: 'Sample Reviewer',
            isSample: true,
        },
        tabs: [{ key: tab, url: `/admin/doctors/d-1?tab=${tab}` }],
        tab,
        profile: null,
        credentials: null,
        schedule: null,
        fees: null,
        duty: null,
        history: null,
        status: null,
        account: null,
        actions: { back: '/admin/doctors' },
        ...over,
    };
}

function documentType(over: Partial<DocumentTypeRow> = {}): DocumentTypeRow {
    return {
        code: 'training',
        name: { bn: 'প্রশিক্ষণের সনদ', en: 'Training certificate' },
        isRequired: false,
        requiredWhen: 'always',
        accepts: ['image/jpeg', 'application/pdf'],
        hasNumber: true,
        hasExpiry: true,
        sort: 40,
        isActive: true,
        isLocked: false,
        version: 'W/"t1"',
        save: { url: '/admin/doctor-document-types/t-1', stepUp: true },
        ...over,
    };
}

const documentTypes: DocumentTypesPageProps = {
    types: [
        documentType({
            code: 'bmdc_registration',
            name: { bn: 'বিএমডিসি রেজিস্ট্রেশন', en: 'BMDC registration' },
            isRequired: true,
            isLocked: true,
            sort: 10,
        }),
        documentType({
            code: 'nid',
            name: { bn: 'এনআইডি', en: 'NID' },
            hasNumber: false,
            sort: 20,
        }),
        documentType(),
    ],
    formats: ['image/jpeg', 'image/png', 'application/pdf'],
    actions: {
        create: { url: '/admin/doctor-document-types', stepUp: true },
        specialities: '/admin/specialities',
    },
};

const status: DoctorShowPageProps['status'] = {
    save: {
        url: '/admin/doctors/d-1/status',
        stepUp: true,
    },
    allowed: ['suspend', 'hide'],
    supervisedShifts: [
        {
            id: 'sh-1',
            startsAt: '2026-12-28T02:00:00Z',
            endsAt: '2026-12-28T08:00:00Z',
            rosterUrl: '/admin/roster?week=1',
        },
    ],
};

const missing = [{ typeCode: 'nid', typeName: { bn: 'এনআইডি', en: 'NID' } }];

const screens: Record<string, ReactElement> = {
    'AD-10-applications': <DoctorApplicationsIndex {...list} />,
    ...Object.fromEntries(
        ['renewals', 'profile_changes', 'documents_missing'].map((tab) => [
            `AD-10-${tab.replace('_', '-')}`,
            <DoctorApplicationsIndex key={tab} {...list} {...lists[tab]} />,
        ]),
    ),
    'AD-11-review': (
        <DoctorApplicationShow
            {...application({
                hasNumberClash: true,
                missingDocuments: missing,
            })}
        />
    ),
    'AD-12-profile': (
        <DoctorShow
            {...doctor({ profile: { ...profile, pendingChange }, status })}
        />
    ),
    'AD-12-credentials': (
        <DoctorShow {...doctor({ tab: 'credentials', credentials })} />
    ),
    'AD-12-history': <DoctorShow {...doctor({ tab: 'history', history })} />,
    'AD-13-document-types': <DoctorDocumentTypes {...documentTypes} />,
};

/** A document with a file nobody can open (plan-WP-25 decision 25): beside the choice stands why it can not be accepted. */
function scanned(check: 'waiting' | 'refused' | 'unchecked') {
    const paper = sampleCredential({
        files: [
            sampleFile(),
            sampleFile({ link: null, isOpened: false, check }),
        ],
    });
    const [renewal] = credentials.credentials;

    return {
        application: (
            <DoctorApplicationShow {...application({ credentials: [paper] })} />
        ),
        doctor: (
            <DoctorShow
                {...doctor({
                    tab: 'credentials',
                    credentials: {
                        ...credentials,
                        credentials: [{ ...renewal!, files: paper.files }],
                    },
                })}
            />
        ),
    };
}

describe.each([1440, 390])('at %i wide', (width) => {
    describe.each(combinations)('$theme, $locale', ({ theme, locale }) => {
        it.each(Object.keys(screens))('%s', async (name) => {
            await page.viewport(width, 900);
            await renderKitPage(screens[name]!, {
                theme,
                locale,
                url: '/admin/doctors',
                props: adminShared('ADM'),
            });

            expectFits(width);
            await expectNoAxeViolationsAll();
            await shoot(
                `W11B-${name}-${width}-${locale}${theme === 'dark' ? '-night' : ''}.png`,
                width,
                'wp-09',
            );
        });
    });
});

describe.each(['bn', 'en'] as const)(
    '360 wide with large text, %s',
    (locale) => {
        it.each(Object.keys(screens))('%s', async (name) => {
            await renderNarrow(screens[name]!, {
                locale,
                url: '/admin/doctors',
                props: adminShared('ADM'),
            });
            await expectFitsNarrow();
        });

        it.each([
            ['waiting', 'application', 'not_yet_checked'],
            ['refused', 'application', 'can_not_accept'],
            ['waiting', 'doctor', 'not_yet_checked'],
            ['refused', 'doctor', 'can_not_accept'],
            ['unchecked', 'doctor', 'can_not_accept'],
        ] as const)(
            'says why a document can not be accepted: %s, %s',
            async (check, where, words) => {
                await renderNarrow(scanned(check)[where], {
                    locale,
                    url: '/admin/doctors',
                    props: adminShared('ADM'),
                });

                await expect
                    .element(
                        page.getByText(
                            w(locale, `doctors_admin.file.${words}`),
                        ),
                    )
                    .toBeVisible();
                await expectFitsNarrow();
                await shoot(
                    `W26-scanner-${where}-${check}-360-${locale}.png`,
                    360,
                    'wp-09',
                );
            },
        );
    },
);
