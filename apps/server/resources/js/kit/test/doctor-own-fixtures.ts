// Props of the doctor's own pages for tests (plan-WP-11 group A). Sample people only.
import type {
    ApplicationFormPageProps,
    ApplicationStatusPageProps,
    CredentialsPageProps,
    DoctorConsentPageProps,
    DoctorProfilePageProps,
    DocumentTypeChoice,
    OwnCredential,
    UploadLimits,
} from '@/types/doctors-pages';

const upload: UploadLimits = {
    maxPictures: 4,
    pictureMaxMb: 50,
    pdfMaxMb: 10,
    pdfMaxPages: 30,
};

const type = (
    code: string,
    bn: string,
    en: string,
    more: Partial<DocumentTypeChoice> = {},
): DocumentTypeChoice => ({
    code,
    name: { bn, en },
    isRequired: true,
    accepts: ['image/jpeg', 'image/png', 'application/pdf'],
    hasNumber: false,
    hasExpiry: false,
    ...more,
});

export const documentTypes: DocumentTypeChoice[] = [
    type('bmdc_registration', 'বিএমডিসি সনদ', 'BMDC registration', {
        hasNumber: true,
        hasExpiry: true,
    }),
    type('degree_certificate', 'ডিগ্রির সনদ', 'Degree certificate'),
    type('nid', 'জাতীয় পরিচয়পত্র', 'National ID'),
    type('other', 'অন্যান্য', 'Other', { isRequired: false }),
];

export const degreePdf: OwnCredential = {
    id: 'cred-1',
    typeCode: 'degree_certificate',
    typeName: { bn: 'ডিগ্রির সনদ', en: 'Degree certificate' },
    status: 'pending',
    number: null,
    issuedOn: '2010-06-01',
    expiresOn: null,
    uploadedAt: '2027-01-15T06:00:00Z',
    refusedReason: null,
    files: [
        {
            kind: 'pdf',
            name: 'degree.pdf',
            sizeBytes: 240_000,
            pageCount: 2,
            uploadedAt: '2027-01-15T06:00:00Z',
            openUntil: '2027-01-16T06:00:00Z',
            link: '/console/files/credential/file-1?signature=aa',
        },
    ],
    removeUrl: '/console/application/credentials/cred-1',
};

export const nidPictures: OwnCredential = {
    ...degreePdf,
    id: 'cred-2',
    typeCode: 'nid',
    typeName: { bn: 'জাতীয় পরিচয়পত্র', en: 'National ID' },
    issuedOn: null,
    files: [
        {
            kind: 'picture',
            name: null,
            sizeBytes: 900_000,
            pageCount: null,
            uploadedAt: '2027-01-15T06:00:00Z',
            openUntil: null,
            link: '/console/files/credential/file-2?signature=bb',
        },
    ],
    removeUrl: '/console/application/credentials/cred-2',
};

export const consentText = {
    version: 1,
    title: 'Terms for doctors',
    body: [
        '[DRAFT] Legal draft, not final.',
        'I have read and accept the terms.',
    ],
    isDraft: true,
};

export const formProps: ApplicationFormPageProps = {
    status: 'draft',
    reviewerMessage: null,
    eraseOn: '2027-02-14',
    profile: {
        fullName: 'Sample Nasrin Akter',
        title: 'Dr.',
        sex: 'female',
        languages: ['bn', 'en'],
        bioBn: null,
        bioEn: null,
        contactPhone: '+8801712345678',
        bmdcNumber: 'SAMPLE-771',
    },
    qualifications: [{ degree: 'MBBS', institute: 'SBMC', year: 2010 }],
    specialities: [
        {
            id: 'spec-1',
            name: { bn: 'হৃদরোগ', en: 'Cardiology' },
            isPrimary: true,
        },
    ],
    photoUrl: null,
    credentials: [degreePdf, nidPictures],
    documentTypes,
    missingDocuments: [
        {
            typeCode: 'bmdc_registration',
            typeName: { bn: 'বিএমডিসি সনদ', en: 'BMDC registration' },
        },
    ],
    checkedAgain: {
        name: [],
        bmdcNumber: [],
        degrees: [],
        specialities: [],
        generalPractice: [],
    },
    consent: consentText,
    choices: {
        sexes: ['female', 'male', 'other'],
        languages: ['bn', 'en', 'hi', 'ur', 'ar'],
        specialities: [
            { id: 'spec-1', name: { bn: 'হৃদরোগ', en: 'Cardiology' } },
            { id: 'spec-2', name: { bn: 'শিশুরোগ', en: 'Paediatrics' } },
            { id: 'spec-3', name: { bn: 'চর্মরোগ', en: 'Dermatology' } },
        ],
    },
    limits: {
        maxSpecialities: 2,
        maxQualifications: 3,
        maxCredentials: 20,
        bioMaxChars: 2000,
        upload,
    },
    actions: {
        saveProfile: '/console/application/profile',
        saveQualifications: '/console/application/qualifications',
        saveSpecialities: '/console/application/specialities',
        uploadPhoto: '/console/application/photo',
        uploadCredential: '/console/application/credentials',
        feeOffers: null,
        submit: '/console/application/submit',
        withdraw: null,
    },
    problem: null,
};

export const statusProps: ApplicationStatusPageProps = {
    status: 'applied',
    submittedAt: '2027-01-15T06:00:00Z',
    decidedAt: null,
    rejectedReason: null,
    reapplyFrom: null,
    credentials: [
        { ...degreePdf, removeUrl: null },
        { ...nidPictures, removeUrl: null },
    ],
    actions: { feeOffers: null, start: null },
};

export const credentialsProps: CredentialsPageProps = {
    consentDueUrl: null,
    credentials: [
        {
            ...degreePdf,
            id: 'cred-3',
            typeCode: 'bmdc_registration',
            typeName: { bn: 'বিএমডিসি সনদ', en: 'BMDC registration' },
            status: 'verified',
            number: 'SAMPLE-771',
            expiresOn: '2027-02-20',
            removeUrl: null,
            files: [{ ...degreePdf.files[0], openUntil: null, link: null }],
            isDueSoon: true,
            canRenew: true,
        },
        {
            ...degreePdf,
            id: 'cred-4',
            status: 'rejected',
            refusedReason: 'The scan cannot be read.',
            removeUrl: null,
            isDueSoon: false,
            canRenew: false,
        },
    ],
    missingDocuments: [
        {
            typeCode: 'nid',
            typeName: { bn: 'জাতীয় পরিচয়পত্র', en: 'National ID' },
        },
    ],
    documentTypes,
    limits: upload,
    actions: { upload: '/console/credentials' },
};

export const consentProps: DoctorConsentPageProps = {
    consent: { ...consentText, version: 2 },
    given: { version: 1, at: '2027-01-02T06:00:00Z' },
    isCurrent: false,
    actions: { give: '/console/consent/doctor' },
};

export const profileProps: DoctorProfilePageProps = {
    consentDueUrl: null,
    own: { languages: ['bn', 'en'], contactPhone: '+8801712345678' },
    live: { bioBn: 'পুরোনো লেখা', bioEn: 'The old text.', photoUrl: null },
    pending: null,
    languageChoices: ['bn', 'en', 'hi', 'ur', 'ar'],
    limits: { bioMaxChars: 2000, pictureMaxMb: 50 },
    actions: {
        saveOwn: '/console/profile',
        submitChange: '/console/profile/change',
    },
};
