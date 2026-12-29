// A line about money says the sum, of how much, why and where to, in words, and never that it was sent.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { looks, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { RefundLine as Refund, RefundReason } from '@/types/booking-pages';
import { RefundLine } from './refund-line';

const half: Refund = {
    taka: 600,
    shareBp: 5000,
    reason: 'patient_cancel',
    decidedAt: '2027-01-15T06:00:00Z',
    to: 'original_method',
};

useLooks();

describe.each(looks)('refund line, %s, %s', (locale, theme) => {
    it('has no axe violation', async () => {
        wear(theme);
        const { container } = renderKit(
            <RefundLine refund={half} feeTaka={1200} />,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});

it('says a part as a part of the fee, why and where to', () => {
    renderKit(<RefundLine refund={half} feeTaka={1200} />);

    expect(screen.getByText('To give back: 600৳ of 1,200৳.')).toBeVisible();
    expect(screen.getByText('It goes back the way it was paid.')).toBeVisible();
    expect(screen.getByText(/Cancelled by the patient/)).toHaveTextContent(
        '15/01/2027',
    );
});

it('says all of the fee as all of it', () => {
    renderKit(
        <RefundLine
            refund={{ ...half, taka: 1200, shareBp: 10000, to: 'wallet' }}
            feeTaka={1200}
        />,
    );

    expect(
        screen.getByText('To give back: 1,200৳, all of the fee.'),
    ).toBeVisible();
    expect(
        screen.getByText('It goes to the wallet of the account.'),
    ).toBeVisible();
});

it('says the way it was paid when nobody was asked', () => {
    renderKit(<RefundLine refund={{ ...half, to: null }} feeTaka={1200} />);

    expect(screen.getByText('It goes back the way it was paid.')).toBeVisible();
});

it('says that nothing comes back, and then no way back', () => {
    renderKit(
        <RefundLine
            refund={{ ...half, taka: 0, shareBp: 0, to: 'original_method' }}
            feeTaka={1200}
        />,
    );

    expect(screen.getByText('No money comes back.')).toBeVisible();
    expect(screen.queryByText(/It goes/)).not.toBeInTheDocument();
});

it.each<RefundReason>([
    'patient_cancel',
    'doctor_unavailable',
    'office_cancel',
    'hold_expired_paid',
    'queue_left',
])('never shows a word key for the reason %s', (reason) => {
    const { container } = renderKit(
        <RefundLine refund={{ ...half, reason }} feeTaka={1200} />,
    );

    expect(container).not.toHaveTextContent(/booking[._]/);
});
