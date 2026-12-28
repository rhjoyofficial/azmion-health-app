// A line about money says the sum, of how much, why and where to, in words, and never that it was sent.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { looks, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { RefundLine as Refund, RefundReason } from '@/types/booking-pages';
import { RefundLine } from './refund-line';

const half: Refund = {
    state: 'on_its_way',
    taka: 600,
    walletTaka: 0,
    nettedTaka: 0,
    reason: 'patient_cancel',
    decidedAt: '2027-01-15T06:00:00Z',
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

const said = (refund: Partial<Refund> = {}) =>
    renderKit(<RefundLine refund={{ ...half, ...refund }} feeTaka={1200} />);

it('says a part as a part of the fee, why, and that it is on its way, never that it has come', () => {
    said();

    expect(screen.getByText('To give back: 600৳ of 1,200৳.')).toBeVisible();
    expect(
        screen.getByText('It is on its way. It can take 5 to 7 working days.'),
    ).toBeVisible();
    expect(screen.queryByText(/has been given back/)).toBeNull();
    expect(screen.getByText(/Cancelled by the patient/)).toHaveTextContent(
        '15/01/2027',
    );
});

it('says all of the fee as all of it, and that it was given back once it was', () => {
    said({ taka: 1200, state: 'given_back' });

    expect(
        screen.getByText('To give back: 1,200৳, all of the fee.'),
    ).toBeVisible();
    expect(screen.getByText('It has been given back.')).toBeVisible();
});

it.each(['not_yet', 'second_person'] as const)(
    'names no sum while it is not sure (%s)',
    (state) => {
        const { container } = said({ state, taka: null });

        expect(
            screen.getByText(
                'We are checking how much comes back. You hear from us.',
            ),
        ).toBeVisible();
        expect(container).not.toHaveTextContent('৳');
    },
);

it('says the wallet when all of it goes there, and how much when a part does', () => {
    const { unmount } = said({ walletTaka: 600, state: 'given_back' });
    expect(
        screen.getByText('It goes to the wallet of the account.'),
    ).toBeVisible();
    unmount();

    said({ walletTaka: 200 });
    expect(screen.getByText('200৳ of it goes into the wallet.')).toBeVisible();
});

it('names what paid an open amount apart from what comes back', () => {
    said({ nettedTaka: 40 });

    expect(screen.getByText('To give back: 600৳ of 1,200৳.')).toBeVisible();
    expect(
        screen.getByText('Besides, 40৳ paid an open amount from before.'),
    ).toBeVisible();
});

it('says that nothing comes back, and then no way back', () => {
    said({ taka: 0, state: 'nothing' });

    expect(screen.getByText('No money comes back.')).toBeVisible();
    expect(screen.queryByText(/It goes|on its way|given back/)).toBeNull();
});

it('shows no reason when there is none', () => {
    const { container } = said({ reason: null });

    expect(container).not.toHaveTextContent(/null|Cancelled/);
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
