// AD-11 and the documents of AD-12 after a refused save: somebody changed the record while it was open. The server sends the
// page anew; the page says in its own words that nothing was saved, and stays quiet otherwise.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import {
    sampleCredential,
    sampleIdentity,
} from '@/kit/doctors/review-fixtures';
import { setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import type {
    DoctorApplicationPageProps,
    DoctorShowPageProps,
} from '@/types/doctors-pages';
import DoctorApplicationShow from '../doctor-applications/show';
import DoctorShow from './show';

const application: DoctorApplicationPageProps = {
    version: 'W/"1"',
    status: 'under_review',
    submittedAt: '2026-12-20T06:00:00Z',
    reviewerName: null,
    hasNumberClash: false,
    applicant: {
        fullName: 'Karim Uddin (Sample)',
        title: 'Dr.',
        bmdcNumber: 'SAMPLE-1042',
        sex: 'male',
        languages: ['bn'],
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
    checklist: [],
    reviews: [],
    secondApproval: null,
    isOwnApplication: false,
    retention: null,
    actions: {
        startReview: null,
        decide: null,
        resetSecondStep: null,
        back: '/admin/doctor-applications',
    },
};
const doctor: DoctorShowPageProps = {
    version: 'W/"1"',
    doctor: {
        name: 'Karim Uddin (Sample)',
        title: 'Dr.',
        bmdcNumber: 'SAMPLE-1042',
        status: 'approved',
        isHidden: false,
        isBookable: true,
        credentialsValidUntil: '2030-12-31',
        approvedAt: null,
        approvedBy: null,
        isSample: true,
    },
    tabs: [{ key: 'credentials', url: '/admin/doctors/d-1?tab=credentials' }],
    tab: 'credentials',
    profile: null,
    credentials: {
        credentials: [
            {
                ...sampleCredential(),
                version: 'W/"c1"',
                decide: null,
                correctDates: null,
            },
        ],
        missingDocuments: [],
        afterEnd: null,
        older: null,
    },
    schedule: null,
    fees: null,
    duty: null,
    history: null,
    status: null,
    account: null,
    actions: { back: '/admin/doctors' },
};

describe.each([
    ['AD-11', <DoctorApplicationShow key="a" {...application} />],
    ['AD-12, documents', <DoctorShow key="d" {...doctor} />],
])('%s', (_name, page) => {
    it.each(['bn', 'en'] as const)(
        'says in %s that it changed and that nothing was saved',
        (locale) => {
            setAdminPage('/admin/doctors', {
                errors: { stale_write: 'Someone else changed this.' },
            });
            renderKit(page, { locale });

            expect(
                screen.getByText(w(locale, 'doctors_admin.stale.title')),
            ).toBeInTheDocument();
            expect(
                screen.getByText(w(locale, 'doctors_admin.stale.body')),
            ).toBeInTheDocument();
        },
    );

    it('says nothing after any other answer', () => {
        setAdminPage('/admin/doctors', {
            errors: { reason: 'Give a reason.' },
        });
        renderKit(page, { locale: 'en' });

        expect(
            screen.queryByText(w('en', 'doctors_admin.stale.title')),
        ).not.toBeInTheDocument();
    });
});
