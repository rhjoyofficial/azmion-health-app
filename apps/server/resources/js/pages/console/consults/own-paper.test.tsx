// The own signed paper after the days of reading (plan-WP-17 decision 26): it can be stopped, never changed.
import { screen } from '@testing-library/react';
import { beforeEach, expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { RxOwnPaperProps } from '@/types/prescriptions-pages';
import OwnPaper from './own-paper';

const props: RxOwnPaperProps = {
    signed: {
        prescriptionId: 'p1',
        number: 'RX-2027-000001',
        version: 1,
        status: 'signed',
        signedAt: '2027-01-15T06:00:00Z',
        cancelledAt: null,
        actions: {
            sign: '/console/prescriptions/p1/sign',
            change: '/console/prescriptions/p1/change',
            cancel: '/console/prescriptions/p1/cancel',
            privateWarnings: null,
        },
    },
    words: {
        number: 'RX-2027-000001',
        version: 1,
        date: '2027-01-15',
        label: 'first_visit',
        patient: {
            name: 'Rahima Begum',
            age: '8 months',
            sex: 'female',
            weightKg: '7.5',
        },
        doctor: {
            nameBn: null,
            nameEn: 'Dr. Karim Uddin',
            degrees: 'MBBS',
            bmdcNumber: 'A-12345',
        },
        diagnosis: 'Fever',
        lines: [],
        tests: [],
        adviceBn: null,
        adviceEn: 'Drink enough water',
        followUpOn: null,
    },
    reasonMinChars: 5,
};

beforeEach(() => setPageProps({ auth: { user: { name: 'Dr. Karim Uddin' } } }));

it.each(['en', 'bn'] as const)(
    'shows the paper and only the way to stop it, %s',
    async (locale) => {
        const { container } = renderKit(<OwnPaper {...props} />, { locale });

        // The age as it is signed, months and all.
        expect(container).toHaveTextContent('8 months');
        expect(
            screen.getByRole('button', {
                name: w(locale, 'rx_page.signed.stop'),
            }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', {
                name: w(locale, 'rx_page.signed.change'),
            }),
        ).toBeNull();
        expect(container).not.toHaveTextContent('rx_page.');
        await expectNoAxeViolations(container);
    },
);
