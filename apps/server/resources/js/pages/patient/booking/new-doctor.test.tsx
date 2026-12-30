// PA-37, WB-32 (plan-WP-19 decisions 16 to 19): the offer of a dearer doctor, another doctor at once, another time; four looks, what each
// answer sends, and that nobody pays without the consent or twice.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { forgetTimes } from '@/kit/booking/held-seconds';
import { forgetPayments } from '@/kit/booking/pay-desk';
import {
    lastVisit,
    lineDies,
    serverRefuses,
    visit,
} from '@/kit/booking/visits';
import { signedIn } from '@/kit/test/accounts';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { NewDoctorPage } from '@/types/booking-pages';
import {
    cancelled,
    doctorOut,
    given,
    movedByDoctor,
    offerChecked,
    offered,
    own,
    show,
} from './mine-fixtures';
import NewDoctor from './new-doctor';
import BookingShow from './show';

const HERE = '/app/people/p1/bookings/b1/new-doctor';
const mine = (key: string, taka = '') =>
    w('en', `booking_new_doctor.${key}`).replace('{taka}', taka);
const button = (name: string) => screen.getByRole('button', { name });
const press = (name: string) => userEvent.click(button(name));
const tick = () => userEvent.click(screen.getByRole('checkbox'));
const YES = { consent: true, version: 3, shown_locale: 'bn' };

beforeEach(() => {
    visit.mockReset();
    signedIn({}, HERE);
});
afterEach(() => {
    forgetPayments();
    forgetTimes();
    vi.useRealTimers();
});

const STATES: Record<string, NewDoctorPage> = {
    offer: offered,
    'due not allowed': {
        ...offered,
        offer: { ...offered.offer!, dueAllowed: false },
    },
    'wallet covers all': {
        ...offered,
        offer: { ...offered.offer!, walletTaka: 300, leftTaka: 0 },
    },
    'time over': {
        ...offered,
        offer: { ...offered.offer!, until: offered.offer!.serverNow },
    },
    'may not pay': {
        ...offered,
        consent: null,
        offer: {
            ...offered.offer!,
            walletTaka: 0,
            leftTaka: 0,
            dueAllowed: false,
            acceptUrl: null,
        },
    },
    'being checked': offerChecked,
    cheaper: given,
    same: { ...given, newTaka: 1200 },
    'new time': movedByDoctor,
};

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the new doctor, %s',
    (_name, { locale, theme }) => {
        it.each(Object.entries(STATES))(
            '%s, axe clean',
            async (_state, page) => {
                applyTheme(theme);
                const { container } = renderKit(<NewDoctor {...page} />, {
                    locale,
                });

                expect(
                    screen.getByRole('heading', { level: 1 }),
                ).toHaveTextContent(
                    w(locale, `booking_new_doctor.title.${page.kind}`),
                );
                await expectNoAxeViolations(container);
            },
        );
    },
);

describe('a dearer doctor', () => {
    it('shows the number of the doctor, both prices, the wallet and what is left', () => {
        renderKit(<NewDoctor {...offered} />);

        expect(screen.getByText(/A-654321/)).toBeVisible();
        const sums = [...document.querySelectorAll('dl div')].map(
            ({ textContent }) => textContent,
        );
        expect(sums).toEqual([
            `${mine('price.old')}1,200৳`,
            `${mine('price.new')}1,500৳`,
            `${mine('price.more')}300৳`,
            `${mine('price.wallet')}100৳`,
            `${mine('price.left')}200৳`,
        ]);
    });

    it('pays the rest now, with the wallet first and the consent in the same press', async () => {
        renderKit(<NewDoctor {...offered} />);
        await tick();
        await press(mine('yes.pay', '200৳'));

        const [url, options] = lastVisit();
        expect(url).toBe(offered.offer!.acceptUrl);
        expect(options?.data).toEqual({
            use_wallet: true,
            total: 200,
            instead: false,
            offer_id: 'o1',
            settle: 'pay_now',
            ...YES,
        });
    });

    it('leaves the rest open, without any payment', async () => {
        renderKit(<NewDoctor {...offered} />);
        await tick();
        await userEvent.click(
            screen.getByRole('radio', { name: mine('how.due') }),
        );
        await press(mine('yes.due'));

        expect(lastVisit()[1]?.data).toEqual({
            offer_id: 'o1',
            settle: 'due',
            ...YES,
        });
    });

    it('sends nothing without the tick, and says so beside it', async () => {
        renderKit(<NewDoctor {...offered} />);
        await press(mine('yes.pay', '200৳'));

        expect(screen.getByText(mine('consent.first'))).toBeVisible();
        expect(visit).not.toHaveBeenCalled();
    });

    it('takes the tick off when another text comes', async () => {
        const view = renderKit(<NewDoctor {...offered} />);
        await tick();
        view.rerender(
            <NewDoctor
                {...offered}
                consent={{ ...offered.consent!, version: 4 }}
            />,
        );

        expect(screen.getByRole('checkbox')).not.toBeChecked();
    });

    it('never offers a second payment after a lost answer', async () => {
        renderKit(<NewDoctor {...offered} />);
        await tick();
        await press(mine('yes.pay', '200৳'));
        lineDies();

        expect(
            await screen.findByRole('button', {
                name: w('en', 'booking_steps.failed.look'),
            }),
        ).toBeVisible();
        expect(button(mine('yes.pay', '200৳'))).toBeDisabled();
    });

    it('asks once before a no, and tells what comes after it', async () => {
        renderKit(<NewDoctor {...offered} />);
        await press(mine('no'));
        const window = screen.getByRole('alertdialog');
        expect(window).toHaveTextContent(mine('no.body'));
        await userEvent.click(
            within(window).getByRole('button', { name: mine('no') }),
        );

        expect(lastVisit()[0]).toBe(offered.offer!.declineUrl);
        expect(lastVisit()[1]?.data).toEqual({ offer_id: 'o1' });
    });

    it('lets whoever may not pay say no, and nothing else', () => {
        renderKit(<NewDoctor {...STATES['may not pay']} />);

        expect(screen.getByText(mine('may_not_pay'))).toBeVisible();
        expect(button(mine('no'))).toBeEnabled();
        expect(screen.queryByRole('checkbox')).toBeNull();
    });

    it('asks for no money while a payment is being looked at, says until when, and still takes a no', () => {
        renderKit(<NewDoctor {...offerChecked} />);

        expect(screen.getByText(mine('checked.title'))).toBeVisible();
        expect(
            screen.getByText(/You hear from us by .*16\b.*2027/),
        ).toBeVisible();
        // The sums of the wallet are those of the next payment, and there is none now.
        expect(screen.queryByText(mine('price.left'))).toBeNull();
        expect(screen.queryByText(mine('may_not_pay'))).toBeNull();
        expect(screen.queryByRole('checkbox')).toBeNull();
        expect(screen.queryByRole('radio')).toBeNull();
        expect(button(mine('no'))).toBeEnabled();
    });

    it('has no question any more when the time is over', () => {
        renderKit(<NewDoctor {...STATES['time over']} />);

        expect(screen.getByText(mine('clock.over'))).toBeVisible();
        expect(screen.queryByRole('button', { name: mine('no') })).toBeNull();
    });
});

describe('what is done already', () => {
    it.each([
        ['an offer', offered],
        ['a doctor who has it already', given],
    ])(
        'says before the yes what the new doctor can see after it: %s',
        (_, page) => {
            renderKit(<NewDoctor {...page} />);
            expect(
                screen.getByText(
                    /If you agree, they can see what you have sent here\.$/,
                ),
            ).toBeTruthy();
        },
    );

    it('asks for the yes to a doctor who has it already, and offers the ways out', async () => {
        renderKit(<NewDoctor {...given} />);
        expect(screen.getByText(mine('done.less', '200৳'))).toBeVisible();
        expect(button(mine('cancel'))).toBeEnabled();
        await tick();
        await press(mine('consent.give'));

        expect(lastVisit()[0]).toBe('/app/people/p1/bookings/b1/consent');
        expect(lastVisit()[1]?.data).toEqual(YES);
    });

    it('says before a cancel whose money it is when somebody else paid', async () => {
        renderKit(
            <NewDoctor
                {...movedByDoctor}
                cancel={{
                    ...movedByDoctor.cancel!,
                    paidBy: { who: 'helper', name: 'Karim Uddin' },
                }}
            />,
        );
        await press(mine('cancel'));

        expect(screen.getByRole('alertdialog')).toHaveTextContent(
            'goes back to Karim Uddin',
        );
    });

    it('takes "this time fits me", and a refusal is said there', async () => {
        renderKit(<NewDoctor {...movedByDoctor} />);
        await press(mine('time.ok'));
        expect(lastVisit()[0]).toBe(movedByDoctor.agreeUrl);
        serverRefuses({ form: 'This booking has changed.' });

        expect(
            await screen.findByText('This booking has changed.'),
        ).toBeVisible();
    });
});

describe('the page of the booking', () => {
    const acted = (kind: 'offer' | 'new_doctor' | 'new_time') => ({
        kind,
        url: HERE,
    });

    it('asks one question at a time: beside an offer nothing else is offered for a doctor who cannot come', () => {
        const view = renderKit(
            <BookingShow
                {...doctorOut}
                own={{ ...doctorOut.own!, doctorActed: acted('offer') }}
            />,
        );
        expect(
            screen.getByRole('link', {
                name: w('en', 'booking_mine.acted.offer_open'),
            }),
        ).toHaveAttribute('href', HERE);
        expect(
            screen.queryByText(w('en', 'booking_mine.doctor_out.title')),
        ).toBeNull();

        view.rerender(<BookingShow {...doctorOut} />);
        expect(
            screen.getByText(w('en', 'booking_mine.doctor_out.title')),
        ).toBeVisible();
    });

    it.each(['new_doctor', 'new_time'] as const)(
        'leads on after %s',
        (kind) => {
            renderKit(
                <BookingShow
                    {...show}
                    own={{ ...own, doctorActed: acted(kind) }}
                />,
            );

            expect(
                screen.getByRole('link', {
                    name: w('en', `booking_mine.acted.${kind}_open`),
                }),
            ).toHaveAttribute('href', HERE);
        },
    );

    it('says after a cancel by the doctor what happened, who did it and never why', () => {
        renderKit(
            <BookingShow
                {...cancelled}
                own={{
                    ...cancelled.own!,
                    doctorActed: { kind: 'cancelled', url: null },
                    cancelledBy: { who: 'doctor', name: null },
                }}
            />,
        );

        expect(
            screen.getByText(w('en', 'booking_mine.acted.cancelled')),
        ).toBeVisible();
        expect(
            screen.getByText(w('en', 'booking_mine.by.cancelled.doctor')),
        ).toBeVisible();
    });
});
