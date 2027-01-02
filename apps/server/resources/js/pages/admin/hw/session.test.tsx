// AD-65 the pages inside a session (plan-WP-24 decisions 23 to 27): every way on stays in the session, the yes is a code for the very text on the
// screen and never a tick, the wallet is never offered, and the call of a health worker has no chat, no papers and no bell.
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import * as made from '@/kit/test/help-samples';
import BookDoctors from './book-doctors';
import BookStart from './book-start';
import BookTimes from './book-times';
import HelpBooking from './booking';
import HelpCall from './call';
import Emergency from './emergency';
import HelpHome from './session';
import Wait from './wait';

vi.mock('@/kit/admin/request-json', () => ({
    requestJson: vi.fn(async () => ({ ok: false, status: 404, errors: {} })),
}));
vi.mock('@/kit/call/live', () => ({ default: () => null }));

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const sent = () => post.mock.calls.map(([url, data]) => [url, data]);
const answered = (options = post.mock.lastCall?.[2]) =>
    act(() => {
        const visit = options as VisitOptions;
        visit.onSuccess?.({ props: {} } as never);
        visit.onFinish?.({} as never);
    });

const pages: Record<string, ReactElement> = {
    home: <HelpHome {...made.home} />,
    'nothing booked': <HelpHome {...made.home} bookings={[]} />,
    booking: <HelpBooking {...made.booking} />,
    paid: <HelpBooking {...made.paid} />,
    start: <BookStart {...made.start} />,
    doctors: <BookDoctors {...made.doctors} />,
    times: <BookTimes {...made.times} />,
    emergency: <Emergency {...made.emergency} />,
    wait: <Wait {...made.wait} />,
    call: <HelpCall {...made.call} />,
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(made.AT, { permissions: ['accounts.assist.lookup_phone'] });
});

describe.each(Object.entries(pages))('%s', (_name, node) => {
    it.each(LOOKS.map((wanted) => [lookName(wanted), wanted] as const))(
        'has no axe violation, %s',
        async (_look, wanted) => {
            applyTheme(wanted.theme);
            const { container } = renderKit(node, { locale: wanted.locale });

            await expectNoAxeViolations(container);
        },
    );

    it('leads nowhere into the pages of the patient', () => {
        renderKit(node);
        const links = [...document.querySelectorAll('a[href]')].map((one) =>
            one.getAttribute('href'),
        );

        expect(links.filter((href) => /^\/app(\/|$)/.test(href!))).toEqual([]);
    });
});

describe('the yes to the consult', () => {
    const button = (key: string) =>
        screen.getByRole('button', { name: w('en', key) });

    it('has no tick for the worker', () => {
        renderKit(<HelpBooking {...made.booking} form={null} />);

        expect(screen.queryByRole('checkbox')).toBeNull();
    });

    it('says before the payment that the patient has not agreed, and what happens then', () => {
        const words = w('en', 'assist.pay_without_yes');
        const { rerender } = renderKit(<HelpBooking {...made.booking} />);
        expect(screen.getByText(words)).toBeVisible();
        expect(screen.queryByText(w('en', 'assist.yes_given'))).toBeNull();

        rerender(
            <HelpBooking
                {...made.booking}
                consent={{ ...made.booking.consent, isGiven: true, texts: [] }}
            />,
        );
        expect(screen.queryByText(words)).toBeNull();
        expect(screen.getByText(w('en', 'assist.yes_given'))).toBeVisible();
    });

    it('sends a code for the text on the screen, and another text needs another code', async () => {
        renderKit(<HelpBooking {...made.booking} form={null} />);
        expect(screen.queryByRole('textbox')).toBeNull();
        await userEvent.click(button('assist.yes_send'));
        expect(sent()).toEqual([
            [made.booking.consent.codeUrl, { version: 3, shown_locale: 'bn' }],
        ]);
        answered();
        expect(button('assist.yes_check')).toBeInTheDocument();

        await userEvent.click(button('assist.read_in.en'));
        expect(
            screen.getByText('I agree to this consult by video.'),
        ).toBeInTheDocument();
        await userEvent.click(button('assist.yes_send'));
        expect(sent()[1]).toEqual([
            made.booking.consent.codeUrl,
            { version: 4, shown_locale: 'en' },
        ]);
    });
});

it('pays at the bank alone, never with a wallet', async () => {
    renderKit(<HelpBooking {...made.booking} form={null} />);
    await userEvent.click(
        screen.getByRole('button', { name: w('en', 'assist.pay_go') }),
    );

    expect(sent()).toEqual([
        [made.booking.pay!.url, { use_wallet: false, total: 1200 }],
    ]);
    expect(document.body.textContent).not.toMatch(/wallet|token/i);
});

it('does not show the form again once it is written', () => {
    renderKit(<HelpBooking {...made.paid} />);

    expect(
        screen.getByText(w('en', 'assist.form_written')),
    ).toBeInTheDocument();
    expect(screen.queryByRole('textbox')).toBeNull();
});

it('has no chat, no papers and no bell in the call', () => {
    renderKit(
        <HelpCall
            {...made.call}
            state={{
                ...made.call.state,
                ring: {
                    id: 'r1',
                    isRinging: true,
                    endsAt: '2027-01-15T07:00:45Z',
                    declinedAt: null,
                },
            }}
        />,
    );

    expect(screen.queryByRole('textbox')).toBeNull();
    expect(
        screen.queryByRole('button', { name: w('en', 'call.ring.decline') }),
    ).toBeNull();
});
