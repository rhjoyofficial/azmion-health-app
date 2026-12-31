// The record behind an emergency access (plan-WP-19 decision 22): it leaves the page when the time is over, also when the page slept.
import { act, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import type * as Json from '@/kit/admin/request-json';
import { forgetTimes } from '@/kit/booking/held-seconds';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { history } from '@/kit/test/work-samples';
import type { EmergencyShowPage } from '@/types/work-pages';
import EmergencyRecord from './show';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', async (original) => ({
    ...(await original<typeof Json>()),
    requestJson,
}));

const NOW = Date.parse('2027-01-15T06:00:00Z');
const page: EmergencyShowPage = {
    serverNow: '2027-01-15T06:00:00Z',
    expiresAt: '2027-01-15T06:30:00Z',
    historyUrl: '/console/emergency-access/e1/history',
};
const over = () => w('en', 'work_emergency.over');

/** The page sleeps: the time goes on and no timer runs. */
const sleep = (minutes: number) => vi.setSystemTime(NOW + minutes * 60_000);

async function open() {
    const { form: _notHere, ...record } = history;
    requestJson.mockResolvedValue({ ok: true, status: 200, data: record });
    const shown = renderKit(<EmergencyRecord {...page} />, { locale: 'en' });
    await waitFor(() =>
        expect(screen.getByText('Penicillin: Rash')).toBeInTheDocument(),
    );

    return shown;
}

function expectGone() {
    expect(screen.getByText(over())).toBeInTheDocument();
    expect(screen.queryByText('Penicillin: Rash')).toBeNull();
    expect(document.body.textContent).not.toContain('RX-26-000001');
}

beforeEach(() => {
    vi.clearAllMocks();
    forgetTimes();
    setPageProps({ auth: { user: { name: 'Dr. Farhana Haque' } } });
    vi.useFakeTimers({ toFake: ['Date'], now: NOW });
});
afterEach(() => vi.useRealTimers());

it('shows the record without a form of a booking, and how long it stays', async () => {
    await open();

    expect(
        screen.getByText(w('en', 'work_emergency.closes_in', { minutes: 30 })),
    ).toBeInTheDocument();
    expect(screen.queryByText(w('en', 'work_page.patient.form'))).toBeNull();
});

it.each([
    [
        'is looked at again',
        () => document.dispatchEvent(new Event('visibilitychange')),
    ],
    ['gets the focus', () => window.dispatchEvent(new Event('focus'))],
    [
        'comes back with the back button',
        () =>
            window.dispatchEvent(
                new PageTransitionEvent('pageshow', { persisted: true }),
            ),
    ],
])(
    'takes the record off the page when it %s after 40 minutes',
    async (_when, wake) => {
        await open();
        sleep(40);
        act(() => void wake());

        expectGone();
    },
);

it('starts anew with a new time of the server', async () => {
    const { rerender } = await open();
    sleep(40);
    act(() => void document.dispatchEvent(new Event('visibilitychange')));
    expectGone();

    rerender(
        <EmergencyRecord
            {...page}
            serverNow="2027-01-15T06:40:00Z"
            expiresAt="2027-01-15T07:10:00Z"
        />,
    );
    await waitFor(() =>
        expect(screen.getByText('Penicillin: Rash')).toBeInTheDocument(),
    );
});

it.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'has no fault for a screen reader, open and over, %s',
    async (_name, { locale, theme }) => {
        applyTheme(theme);
        requestJson.mockResolvedValue({ ok: true, status: 200, data: history });
        const { container } = renderKit(<EmergencyRecord {...page} />, {
            locale,
        });
        await waitFor(() =>
            expect(screen.getByText('Penicillin: Rash')).toBeInTheDocument(),
        );
        await expectNoAxeViolations(container);
        sleep(40);
        act(() => void window.dispatchEvent(new Event('focus')));
        await expectNoAxeViolations(container);
    },
);
