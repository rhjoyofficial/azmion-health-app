// The props of the pages about fees and specialities (plan-WP-11 group C), as the server sends them.
import type {
    DoctorShowPageProps,
    FeeOfferStep,
    FeeOffersPageProps,
    FeeRow,
    SpecialitiesPageProps,
} from '@/types/doctors-pages';

export const HEART = { bn: 'হৃদরোগ', en: 'Heart' };
export const GENERAL = { bn: 'সাধারণ চিকিৎসা', en: 'General practice' };

export const DAYS = { first: '2027-01-15', last: '2028-01-15' };
export const BOUNDS = { minTaka: 50, maxTaka: 20000 };

export function feeRow(over: Partial<FeeRow> = {}): FeeRow {
    return {
        id: 'f-now',
        kind: 'scheduled',
        mode: 'video',
        feeTaka: 1500,
        validFrom: '2026-06-01T04:00:00Z',
        isFuture: false,
        withdraw: null,
        ...over,
    };
}

export const waitingFee = feeRow({
    id: 'f-next',
    feeTaka: 1800,
    // The first moment of 1 February in Dhaka.
    validFrom: '2027-01-31T18:00:00Z',
    isFuture: true,
    withdraw: {
        url: '/admin/specialities/s-heart/fees/f-next',
        stepUp: true,
    },
});

export function offerStep(over: Partial<FeeOfferStep> = {}): FeeOfferStep {
    return {
        id: 'o-1',
        madeBy: 'admin',
        feeTaka: 600,
        appliesFrom: '2027-02-01',
        note: 'For your evening hours',
        status: 'open',
        madeAt: '2027-01-14T10:30:00Z',
        answeredAt: null,
        answerReason: null,
        feeWithdrawnAt: null,
        ...over,
    };
}

export const talk = {
    id: 't-1',
    speciality: HEART,
    mode: 'video' as const,
    steps: [
        offerStep({
            id: 'o-0',
            madeBy: 'doctor',
            feeTaka: 1200,
            appliesFrom: null,
            note: null,
            status: 'countered',
            madeAt: '2027-01-13T10:30:00Z',
            answeredAt: '2027-01-14T10:30:00Z',
        }),
        offerStep(),
    ],
};

export const oldTalk = {
    id: 't-0',
    speciality: HEART,
    mode: 'audio' as const,
    steps: [
        offerStep({
            id: 'o-9',
            madeBy: 'doctor',
            appliesFrom: null,
            note: null,
            status: 'withdrawn',
            answerReason: 'application rejected',
        }),
        offerStep({
            id: 'o-10',
            status: 'accepted',
            feeWithdrawnAt: '2027-01-14T11:00:00Z',
        }),
    ],
};

export const ownOffers: FeeOffersPageProps = {
    consentDueUrl: null,
    threads: [talk, oldTalk],
    speciality: HEART,
    modes: ['video', 'audio'],
    bounds: BOUNDS,
    canAccept: true,
    actions: {
        propose: null,
        answer: '/console/fee-offers/o-1/answer',
        withdraw: null,
    },
};

export const specialitiesPage: SpecialitiesPageProps = {
    catalogue: {
        departments: [
            {
                id: 'd-med',
                name: { bn: 'মেডিসিন', en: 'Medicine' },
                sort: 1,
                isActive: true,
                version: 'v-med',
                saveUrl: '/admin/departments/d-med',
            },
            {
                id: 'd-old',
                name: { bn: 'পুরোনো বিভাগ', en: 'Old department' },
                sort: 9,
                isActive: false,
                version: 'v-old',
                saveUrl: '/admin/departments/d-old',
            },
        ],
        specialities: [
            {
                id: 's-gp',
                name: GENERAL,
                departmentId: 'd-med',
                isGp: true,
                sort: 1,
                isActive: true,
                primaryDoctorCount: 3,
                version: 'v-gp',
                saveUrl: '/admin/specialities/s-gp',
            },
            {
                id: 's-heart',
                name: HEART,
                departmentId: 'd-med',
                isGp: false,
                sort: 2,
                isActive: true,
                primaryDoctorCount: 0,
                version: 'v-heart',
                saveUrl: '/admin/specialities/s-heart',
            },
        ],
        createDepartment: '/admin/departments',
        createSpeciality: '/admin/specialities',
        documentTypes: '/admin/doctor-document-types',
    },
    fees: {
        grids: [
            {
                id: 's-heart',
                name: HEART,
                fees: [feeRow(), waitingFee],
                isScheduledFeeMissing: false,
                setFee: {
                    url: '/admin/specialities/s-heart/fees',
                    stepUp: true,
                },
            },
            {
                id: 's-gp',
                name: GENERAL,
                fees: [],
                isScheduledFeeMissing: true,
                setFee: { url: '/admin/specialities/s-gp/fees', stepUp: true },
            },
        ],
        bounds: BOUNDS,
        startDays: DAYS,
    },
};

export const feesTab: NonNullable<DoctorShowPageProps['fees']> = {
    specialities: [
        {
            id: 's-heart',
            name: HEART,
            isPrimary: true,
            isCurrent: true,
            ownFees: [feeRow({ feeTaka: 2500 })],
            specialityFees: [
                { kind: 'scheduled', mode: 'video', feeTaka: 1500 },
                { kind: 'scheduled', mode: 'audio', feeTaka: 1100 },
            ],
        },
    ],
    bounds: BOUNDS,
    startDays: DAYS,
    threads: [talk],
    actions: {
        setFee: { url: '/admin/doctors/d-1/fees', stepUp: true },
        makeOffer: null,
        answerOffer: null,
        withdrawOffer: {
            url: '/admin/doctors/d-1/fee-offers/o-1',
            stepUp: true,
        },
    },
};

/** The page around the tab: only what the tab reads of it. */
export function doctorPage(
    status: DoctorShowPageProps['doctor']['status'] = 'approved',
): DoctorShowPageProps {
    return {
        version: 'W/"1"',
        doctor: {
            name: 'Karim Uddin',
            title: 'Dr.',
            bmdcNumber: 'A-12345',
            status,
            isHidden: false,
            isBookable: status === 'approved',
            credentialsValidUntil: '2030-12-31',
            approvedAt: null,
            approvedBy: null,
            isSample: true,
        },
        tabs: [{ key: 'fees', url: '/admin/doctors/d-1?tab=fees' }],
        tab: 'fees',
        profile: null,
        credentials: null,
        schedule: null,
        fees: feesTab,
        duty: null,
        history: null,
        status: null,
        account: null,
        actions: { back: '/admin/doctors' },
    };
}
