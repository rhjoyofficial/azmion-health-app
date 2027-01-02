// The page after a time was picked: one page, in the order of a consult, and paying never throws words away (plan-WP-12, decisions 16, 23,
// 25 and 27).
import { act, fireEvent, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { forgetPayments } from '@/kit/booking/pay-desk';
import { PAGE, consentStep, stepsPage } from '@/kit/booking/test-fixtures';
import {
    lastVisit,
    lineDies,
    serverAnswers,
    serverFails,
    serverRefuses,
    visit,
} from '@/kit/booking/visits';
import { signedIn } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { BookingStepsPage } from '@/types/booking-pages';
import BookingSteps from './steps';

const given: BookingStepsPage = {
    ...stepsPage,
    consent: { ...consentStep, state: 'given', giveUrl: null },
};

const pay = () => screen.getByRole('button', { name: 'Go to payment' });
const problem = () => screen.getByRole('textbox', { name: /What is wrong/ });

beforeEach(() => {
    visit.mockReset();
    signedIn({}, PAGE);
});

afterEach(() => {
    vi.useRealTimers();
    forgetPayments();
});

describe('BookingSteps', () => {
    it('shows what is held, and 999 one tap away', async () => {
        renderKit(<BookingSteps {...stepsPage} />);

        expect(screen.getByText('Dr. Ayesha Siddiqua')).toBeVisible();
        expect(screen.getByText('500৳')).toBeVisible();
        expect(
            screen.getByRole('link', { name: 'Emergency: call 999' }),
        ).toHaveAttribute('href', 'tel:999');
        expect(
            screen.getByRole('link', { name: 'Danger signs and hospitals' }),
        ).toHaveAttribute('href', stepsPage.emergencyUrl);
        await expectNoAxeViolations();
    });

    it('says what comes back as a part, not as an amount', () => {
        renderKit(<BookingSteps {...stepsPage} />);
        expect(screen.getByText(/Later than that/)).toHaveTextContent(
            'get 50% back',
        );
    });

    it('pays without a form: it can be written until the consult begins', async () => {
        const user = userEvent.setup();

        renderKit(<BookingSteps {...given} />);
        await user.dblClick(pay());

        expect(visit).toHaveBeenCalledTimes(1);
        expect(lastVisit()).toMatchObject([
            `${PAGE}/pay`,
            // The page with the sum: nothing is paid from here.
            { method: 'get' },
        ]);
    });

    it('saves what was typed before it pays', async () => {
        const user = userEvent.setup();

        renderKit(<BookingSteps {...given} />);
        await user.type(problem(), 'Fever');
        await user.click(pay());
        expect(lastVisit()[0]).toBe(`${PAGE}/intake`);

        serverAnswers();
        expect(lastVisit()[0]).toBe(`${PAGE}/pay`);
    });

    it('does not pay over words that could not be saved, unless told to', async () => {
        const user = userEvent.setup();

        renderKit(<BookingSteps {...given} />);
        await user.type(problem(), 'Fever');
        await user.click(pay());
        serverRefuses({ 'answers.problem': 'No.' });

        expect(visit).toHaveBeenCalledTimes(1);
        expect(
            screen.getByText('What you wrote is not saved yet.'),
        ).toBeVisible();
        await user.click(pay());
        expect(lastVisit()[0]).toBe(`${PAGE}/pay`);
    });

    it('asks for the yes first', async () => {
        const user = userEvent.setup();

        renderKit(<BookingSteps {...stepsPage} />);
        await user.click(pay());

        expect(visit).not.toHaveBeenCalled();
        expect(
            screen.getByText('Give your consent first, then pay.'),
        ).toBeVisible();
    });

    // Nothing was sent, so nothing is in doubt.
    it.each([
        ['the line dies', () => lineDies(), 'lost.try_again'],
        ['the server fails', () => serverFails(), 'failed.try_again'],
    ])(
        'says so when %s before the page with the sum came',
        async (_how, ends, words) => {
            const user = userEvent.setup();

            renderKit(<BookingSteps {...given} />);
            await user.click(pay());
            ends();

            expect(screen.getByRole('alert')).toHaveTextContent(
                w('en', `booking_steps.${words}`),
            );
            expect(document.body).not.toHaveTextContent(
                w('en', 'booking_steps.failed.look'),
            );
            expect(
                screen.getByRole('button', {
                    name: w('en', 'booking_steps.let_go.button'),
                }),
            ).toBeEnabled();
            await user.click(pay());
            expect(visit).toHaveBeenCalledTimes(2);
            expect(screen.queryByRole('alert')).toBeNull();
        },
    );

    it('tells a caregiver who may not pay that the patient pays', () => {
        renderKit(
            <BookingSteps
                {...given}
                barName="Rahima Begum"
                pay={{ kind: 'redirect', url: null }}
            />,
        );
        expect(screen.getByText(/You may not pay/)).toBeVisible();
        expect(screen.getByText('Acting for Rahima Begum')).toBeVisible();
    });

    it('says why the form is closed to an older agreement, and still pays', () => {
        renderKit(
            <BookingSteps
                {...given}
                intake={null}
                voice={null}
                formClosed="Your link is older than our text."
            />,
        );
        expect(
            screen.getByText('Your link is older than our text.'),
        ).toBeVisible();
        expect(screen.queryByRole('textbox')).toBeNull();
        expect(pay()).toBeEnabled();
    });

    // VERIFY-13a M1.
    it('asks for no money while money for it is looked at, and says until when', async () => {
        renderKit(
            <BookingSteps {...given} checkedUntil="2027-01-16T06:00:00Z" />,
        );

        expect(screen.getByText(/by 16\/01\/2027 12:00/)).toHaveTextContent(
            /Do not pay again/,
        );
        expect(
            screen.queryByRole('button', { name: 'Go to payment' }),
        ).toBeNull();
        expect(screen.queryByRole('timer')).toBeNull();
        expect(screen.queryByText('This time is held for you')).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Let this time go' }),
        ).toBeVisible();
        expect(problem()).toBeVisible();
        await expectNoAxeViolations();
    });

    it('lets the time go after a question', async () => {
        const user = userEvent.setup();

        renderKit(<BookingSteps {...stepsPage} />);
        await user.click(
            screen.getByRole('button', { name: 'Let this time go' }),
        );
        expect(visit).not.toHaveBeenCalled();
        await user.click(
            screen.getByRole('button', { name: 'Let this time go' }),
        );
        expect(lastVisit()).toMatchObject([
            `${PAGE}/cancel`,
            { method: 'post', data: { share_bp: null, version: null } },
        ]);
    });

    // WALK-W12A-3, 6: the time was let go, and only the answer got lost.
    it.each([
        ['the line dies', () => lineDies(), 'lost.let_go'],
        ['the server fails', () => serverFails(), 'failed.let_go'],
    ])(
        'claims nothing about the time when %s, and offers to look',
        async (_how, ends, words) => {
            const user = userEvent.setup();
            const name = w('en', 'booking_steps.let_go.button');
            const says = w('en', `booking_steps.${words}`);

            renderKit(<BookingSteps {...stepsPage} />);
            await user.click(screen.getByRole('button', { name }));
            await user.click(screen.getByRole('button', { name }));
            ends();

            const question = screen.getByRole('alertdialog');
            expect(question).toHaveTextContent(says);
            expect(question).toHaveTextContent(
                w('en', 'booking_steps.doubt.let_go'),
            );
            await user.click(
                within(question).getByRole('button', {
                    name: w('en', 'booking_steps.failed.look_let_go'),
                }),
            );
            expect(lastVisit()[1]).toMatchObject({ method: 'get' });
            // It is still held: the question goes, and nothing is left of the fault.
            serverAnswers();
            expect(screen.queryByRole('alertdialog')).toBeNull();
            expect(document.body).not.toHaveTextContent(says);
        },
    );

    it('looks by itself when the time is kept after an answer that got lost', async () => {
        const user = userEvent.setup();
        const name = w('en', 'booking_steps.let_go.button');

        renderKit(<BookingSteps {...stepsPage} />);
        await user.click(screen.getByRole('button', { name }));
        await user.click(screen.getByRole('button', { name }));
        serverFails();
        await user.click(
            screen.getByRole('button', {
                name: w('en', 'booking_steps.let_go.keep'),
            }),
        );

        expect(lastVisit()[1]).toMatchObject({ method: 'get' });
        // The server still fails: the page goes on saying that nobody knows.
        serverFails();
        expect(document.body).toHaveTextContent(
            w('en', 'booking_steps.failed.let_go'),
        );
    });

    it('stops selling when the time is over, and saves the words before it goes on', async () => {
        const user = userEvent.setup();
        const view = renderKit(<BookingSteps {...given} />);

        await user.type(problem(), 'Fever');
        // The server says it: ten minutes later.
        view.rerender(
            <BookingSteps {...given} serverNow="2027-01-15T06:10:00.000Z" />,
        );
        expect(
            screen.queryByRole('button', { name: 'Go to payment' }),
        ).toBeNull();
        expect(problem()).toHaveValue('Fever');
        expect(screen.queryByText('This time is held for you')).toBeNull();

        await user.click(
            screen.getByRole('button', { name: 'Choose a time again' }),
        );
        expect(lastVisit()).toMatchObject([
            `${PAGE}/intake`,
            { data: { answers: { problem: 'Fever' } } },
        ]);
        act(() => serverAnswers());
        expect(lastVisit()[0]).toBe(stepsPage.timesUrl);
    });
});

// The window lies over the page and its 999: so the number stands in it too.
describe('the window that says the session ends', () => {
    it.each([
        ['before the end', 29],
        ['after the end', 31],
    ])('%s: 999 stands in it, and the words stay', (_when, minutes) => {
        vi.useFakeTimers({ shouldAdvanceTime: false });
        signedIn(
            {
                sessionTimeout: {
                    idleMinutes: 30,
                    warnBeforeSeconds: 120,
                    keepaliveUrl: '/session/keepalive',
                    signOutUrl: '/sign-out',
                },
            },
            PAGE,
        );
        renderKit(<BookingSteps {...stepsPage} />);
        fireEvent.change(problem(), { target: { value: 'Fever' } });
        act(() => {
            vi.advanceTimersByTime(minutes * 60_000);
        });

        const numbers = [
            ...screen
                .getByRole('dialog')
                .querySelectorAll<HTMLAnchorElement>('a[href^="tel:"]'),
        ].map((one) => one.getAttribute('href'));

        expect(numbers).toEqual(['tel:999']);
        expect(screen.getByDisplayValue('Fever')).toBeInTheDocument();
    });
});

describe('a doctor now, before it is paid', () => {
    const now: BookingStepsPage = {
        ...stepsPage,
        booking: {
            ...stepsPage.booking,
            startsAt: null,
            endsAt: null,
            doctor: {
                ...stepsPage.booking.doctor,
                name: null,
                title: null,
                speciality: null,
            },
        },
    };

    it('speaks of a place and never of a time that is held', () => {
        renderKit(<BookingSteps {...now} />);
        const t = (key: string) => w('en', `booking_steps.now.${key}`);

        expect(screen.getByText(t('held.title'))).toBeVisible();
        expect(screen.getByText(t('held.doctor'))).toBeVisible();
        expect(
            screen.getByRole('button', { name: t('let_go.button') }),
        ).toBeVisible();
        expect(screen.queryByText(/This time is held/)).toBeNull();
        expect(screen.queryByText(/Let this time go/)).toBeNull();
    });

    it('shows the rules of the line before paying, and none about hours before a start', () => {
        renderKit(
            <BookingSteps
                {...now}
                rules={{
                    ...now.rules,
                    line: {
                        beforeDoctorBp: 10000,
                        afterDoctorBp: 5000,
                        noDoctorBp: 10000,
                    },
                }}
            />,
        );

        expect(
            screen.getByText(
                'Before a doctor takes you: all of the fee comes back.',
            ),
        ).toBeVisible();
        expect(
            screen.getByText('After a doctor has taken you: 50% comes back.'),
        ).toBeVisible();
        expect(
            screen.getByText(
                'If no doctor comes, you get all of the fee back.',
            ),
        ).toBeVisible();
        expect(screen.queryByText(/hours before/)).toBeNull();
    });
});
