// AD-11, the way to the account card (plan-WP-11 decision 4): an applicant who forgot the PIN or lost the SIM is helped on
// the page of the doctor, and this page leads there for whoever may do it.
import { screen } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import {
    sampleCredential,
    sampleIdentity,
} from '@/kit/doctors/review-fixtures';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { DoctorApplicationPageProps } from '@/types/doctors-pages';
import DoctorApplicationShow from './show';

const page = (resetSecondStep: string | null): DoctorApplicationPageProps => ({
    version: 'W/"1"',
    status: 'rejected',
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
    checklist: [],
    reviews: [],
    secondApproval: null,
    isOwnApplication: false,
    retention: null,
    actions: {
        startReview: null,
        decide: null,
        resetSecondStep,
        back: '/admin/doctor-applications',
    },
});

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/doctor-applications/d-1', {
        permissions: ['doctors.applications.decide'],
    });
});

it.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'leads to the page with the account card, %s',
    async (_name, look) => {
        applyTheme(look.theme);
        const { container } = renderKit(
            <DoctorApplicationShow {...page('/admin/doctors/d-1')} />,
            { locale: look.locale },
        );

        expect(
            screen.getByRole('link', {
                name: w(look.locale, 'doctors_admin.account.open'),
            }),
        ).toHaveAttribute('href', '/admin/doctors/d-1');
        await expectNoAxeViolations(container);
    },
);

it('leads nowhere for a reader without the keys of that card', () => {
    renderKit(<DoctorApplicationShow {...page(null)} />);
    expect(
        screen.queryByRole('link', {
            name: w('en', 'doctors_admin.account.open'),
        }),
    ).toBeNull();
});
