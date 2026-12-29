// Rows of a review for the tests and the gallery: made-up people and numbers only.
import type {
    ApprovalReview,
    ReviewCredential,
    ReviewFile,
} from '@/types/doctors-pages';
import type { DoctorIdentityData } from './doctor-identity';

export const sampleIdentity: DoctorIdentityData = {
    name: 'Karim Uddin (Sample)',
    title: 'Dr.',
    bmdcNumber: 'SAMPLE-1042',
    sex: 'male',
    languages: ['bn', 'en'],
    bioBn: 'দশ বছর ধরে রোগী দেখছেন।',
    bioEn: null,
    photoUrl: null,
    qualifications: [
        { degree: 'MBBS', institute: 'Sample Medical College', year: 2012 },
        { degree: 'FCPS', institute: null, year: null },
    ],
    specialities: [
        {
            id: 's-1',
            name: { bn: 'সাধারণ চিকিৎসা', en: 'General practice' },
            isPrimary: true,
        },
        {
            id: 's-2',
            name: { bn: 'শিশু রোগ', en: 'Child health' },
            isPrimary: false,
        },
    ],
};

export function sampleFile(over: Partial<ReviewFile> = {}): ReviewFile {
    return {
        kind: 'pdf',
        sizeBytes: 204_800,
        pageCount: 3,
        link: '/admin/doctors/credential-files/f-1?signature=one',
        askLink: null,
        isOpened: true,
        ...over,
    };
}

export function sampleCredential(
    over: Partial<ReviewCredential> = {},
): ReviewCredential {
    return {
        id: 'c-1',
        typeCode: 'bmdc_registration',
        typeName: { bn: 'বিএমডিসি রেজিস্ট্রেশন', en: 'BMDC registration' },
        isRequired: true,
        status: 'pending',
        number: 'SAMPLE-1042',
        issuedOn: '2026-01-10',
        expiresOn: '2031-01-09',
        hasExpiry: true,
        uploadedAt: '2026-12-20T06:00:00Z',
        checkNote: null,
        isRenewal: false,
        wasAccepted: false,
        numberMatch: 'same',
        files: [sampleFile()],
        ...over,
    };
}

export const sampleReview: ApprovalReview = {
    decision: 'request_changes',
    reason: 'The degree picture is not clear.',
    checklist: [
        { text: 'The number is in the BMDC register', isTicked: true },
        { text: 'The photo shows the same person', isTicked: false },
    ],
    reviewerName: 'Sample Reviewer',
    decidedAt: '2026-12-21T06:00:00Z',
};
