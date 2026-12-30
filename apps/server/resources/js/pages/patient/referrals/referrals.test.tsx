// The two pages of a referral (plan-WP-12 decision 43): the text is read and ticked before a yes, a no needs nothing, and each state
// offers only what the server would take.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { ReferralListPage, ReferralPage } from '@/types/booking-pages';
import ReferralList from './index';
import Referral from './show';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const here = '/app/people/p1/referrals/r1';

const waiting: ReferralPage = {
    barName: null,
    referral: {
        kind: 'referral',
        from: 'Dr. Farhana Haque',
        toDoctor: 'Dr. Nasrin Jahan',
        toSpeciality: null,
        askedAt: '2027-01-15T06:00:00Z',
        until: '2027-02-14T06:00:00Z',
        state: 'waiting',
    },
    reason: 'Pain in the chest on the stairs.',
    text: {
        version: 1,
        locale: 'en',
        title: 'Consent to go to another doctor',
        body: 'Legal draft, not final.\n\nMy doctor asks me to see another doctor.',
    },
    acceptUrl: `${here}/accept`,
    declineUrl: `${here}/decline`,
    bookUrl: null,
    toGone: false,
    bookingUrl: null,
    listUrl: '/app/people/p1/referrals',
};

const agreed: ReferralPage = {
    ...waiting,
    referral: { ...waiting.referral, state: 'agreed' },
    text: null,
    acceptUrl: null,
    bookUrl: '/app/people/p1/book?doctor=d1',
};

const list: ReferralListPage = {
    barName: null,
    bookingsUrl: '/app/people/p1/bookings',
    referrals: {
        data: [{ referral: waiting.referral, url: here }],
        meta: { limit: 25, has_more: false, next_cursor: null },
        links: { next: null },
    },
};

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, here);
});

describe.each(looks)('a referral, %s, %s', (locale, theme) => {
    it.each([
        ['waiting', waiting],
        ['agreed', agreed],
    ])('has no axe violation: %s', async (_name, props) => {
        wear(theme);
        const { container } = renderKit(<Referral {...props} />, { locale });

        await expectNoAxeViolations(container);
    });

    it('has no axe violation: the list', async () => {
        wear(theme);
        const { container } = renderKit(<ReferralList {...list} />, { locale });

        await expectNoAxeViolations(container);
    });
});

it('sends the yes only after the tick, with the version that was read', async () => {
    renderKit(<Referral {...waiting} />);
    expect(screen.getByText('Pain in the chest on the stairs.')).toBeVisible();

    await userEvent.click(screen.getByRole('button', { name: 'I agree' }));
    expect(visit).not.toHaveBeenCalled();
    expect(screen.getByText('Tick the box first.')).toBeVisible();

    await userEvent.click(screen.getByRole('checkbox'));
    await userEvent.click(screen.getByRole('button', { name: 'I agree' }));
    expect(visit).toHaveBeenCalledWith(
        `${here}/accept`,
        expect.objectContaining({
            method: 'post',
            data: { consent: true, version: 1, shown_locale: 'en' },
        }),
    );
});

it('sends a no without a tick', async () => {
    renderKit(<Referral {...waiting} />);
    await userEvent.click(
        screen.getByRole('button', { name: 'No, thank you' }),
    );

    expect(visit).toHaveBeenCalledWith(
        `${here}/decline`,
        expect.objectContaining({ method: 'post' }),
    );
});

it('leads to the times after the yes, and lets the mind be changed', () => {
    renderKit(<Referral {...agreed} />);

    expect(screen.getByRole('link', { name: 'Choose a time' })).toHaveAttribute(
        'href',
        '/app/people/p1/book?doctor=d1',
    );
    expect(
        screen.getByRole('button', { name: 'I changed my mind' }),
    ).toBeVisible();
    expect(screen.queryByRole('checkbox')).toBeNull();
});

it('offers nothing once it is over, and says when the doctor is gone', () => {
    const over = {
        acceptUrl: null,
        declineUrl: null,
        bookUrl: null,
        text: null,
    };
    const { rerender } = renderKit(
        <Referral
            {...waiting}
            {...over}
            referral={{ ...waiting.referral, state: 'expired' }}
        />,
    );
    expect(screen.getByText('The time is over')).toBeVisible();
    expect(screen.queryByRole('button', { name: /agree|thank/ })).toBeNull();

    rerender(<Referral {...agreed} bookUrl={null} toGone />);
    expect(screen.getByText(/cannot be booked now/)).toBeVisible();
    expect(screen.queryByRole('link', { name: 'Choose a time' })).toBeNull();
});

it('lists without the reason', () => {
    renderKit(<ReferralList {...list} />);

    expect(screen.getByText('Waits for your answer')).toBeVisible();
    expect(screen.getByRole('link', { name: 'Read it' })).toHaveAttribute(
        'href',
        here,
    );
    expect(screen.queryByText(/chest/)).toBeNull();
});
