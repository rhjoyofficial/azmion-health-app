// AD-10 and AD-11 after a decision (browser walk N14) and the two words of the dialog that decides (N5).
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import {
    sampleCredential,
    sampleIdentity,
} from '@/kit/doctors/review-fixtures';
import { pageOf, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import type {
    DoctorApplicationPageProps,
    DoctorApplicationsPageProps,
} from '@/types/doctors-pages';
import DoctorApplicationsIndex from './index';
import DoctorApplicationShow from './show';

type Status = DoctorApplicationPageProps['status'];

const application = (status: Status): DoctorApplicationPageProps => ({
    version: 'W/"1"',
    status,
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
});

const list = (status: Status): DoctorApplicationsPageProps => ({
    tab: 'applications',
    tabs: [{ key: 'applications', count: 1, url: '/x' }],
    applications: pageOf([
        {
            name: 'Karim Uddin (Sample)',
            status,
            specialities: [],
            submittedAt: '2026-12-20T06:00:00Z',
            reviewerName: null,
            hasNumberClash: false,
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
});

const nobody = w('en', 'doctors_admin.reviewer.none');

beforeEach(() => setAdminPage('/admin/doctor-applications'));

describe('the reviewer', () => {
    it.each(['approved', 'rejected'] as const)(
        'is not looked for any more once it is %s',
        (status) => {
            const { unmount } = renderKit(
                <DoctorApplicationShow {...application(status)} />,
            );
            expect(screen.queryByText(nobody)).toBeNull();
            unmount();

            renderKit(<DoctorApplicationsIndex {...list(status)} />);
            expect(screen.queryByText(nobody)).toBeNull();
        },
    );

    it('is nobody yet while it waits', () => {
        const { unmount } = renderKit(
            <DoctorApplicationShow {...application('applied')} />,
        );
        expect(screen.getByText(nobody)).toBeInTheDocument();
        unmount();

        renderKit(<DoctorApplicationsIndex {...list('applied')} />);
        expect(screen.getAllByText(nobody).length).toBeGreaterThan(0);
    });
});

it.each(['en', 'bn'] as const)(
    'rejects with another word than the one that closes the dialog, %s',
    (locale) => {
        const [reject, cancel] = [
            w(locale, 'doctors_admin.decide.reject'),
            w(locale, 'common.actions.cancel'),
        ];

        expect(reject).not.toContain(cancel);
    },
);
