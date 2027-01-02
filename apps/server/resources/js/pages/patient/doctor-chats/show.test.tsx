// What was sent to a doctor on duty (plan-WP-21, PA-77): waiting, late, the answer with the name and the number of the doctor.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { DoctorAnswer as DoctorAnswerType } from '@/types/helper-pages';
import { doctorAnswer } from '../helper/samples';
import DoctorAnswer from './show';

const answered = doctorAnswer({
    state: 'answered',
    lines: [
        {
            id: 'x2',
            isDoctor: true,
            text: 'Drink water, and come if it stays.',
            doctor: 'Dr. Farhana Haque, BMDC A-12345',
            at: '2027-01-15T08:05:00Z',
        },
    ],
});

const latePaid = (over: Partial<NonNullable<DoctorAnswerType['paid']>> = {}) =>
    doctorAnswer({
        state: 'late',
        paid: {
            taka: 200,
            paymentUrl: '/app/payments/k1',
            isAsked: false,
            ...over,
        },
    });

const unpaid = doctorAnswer({
    state: 'unpaid',
    fee: {
        taka: 200,
        payBy: '2027-01-15T06:15:00Z',
        payUrl: '/app/people/p1/doctor-chats/c1/pay',
    },
});

beforeEach(() =>
    setPageProps({ auth: { user: null } }, '/app/doctor-chats/c1'),
);

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the answer of a doctor, %s',
    (_name, look) => {
        it.each([
            ['waiting', doctorAnswer()],
            ['answered', answered],
            ['unpaid', unpaid],
            ['late and paid', latePaid()],
        ])('has no axe violation, %s', async (_state, page) => {
            applyTheme(look.theme);
            const { container } = renderKit(<DoctorAnswer {...page} />, look);
            await expectNoAxeViolations(container);
        });
    },
);

it.each([
    ['waiting', doctorAnswer(), 'A doctor on duty will answer here'],
    ['late', doctorAnswer({ state: 'late' }), 'There is no answer yet'],
    ['closed', doctorAnswer({ state: 'closed' }), 'This question is closed'],
    [
        'not paid in time',
        doctorAnswer({ state: 'unpaid_ended' }),
        'This was not sent, because it was not paid in time',
    ],
])('says where it stands: %s', (_state, page, words) => {
    renderKit(<DoctorAnswer {...page} />);

    expect(screen.getByText(words)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Book a visit' })).toHaveAttribute(
        'href',
        '/app/people/p1/book',
    );
});

it('shows the answer with the name and the number of the doctor', () => {
    renderKit(<DoctorAnswer {...answered} />);

    expect(
        screen.getByText('Dr. Farhana Haque, BMDC A-12345'),
    ).toBeInTheDocument();
    expect(
        screen.getByText('Drink water, and come if it stays.'),
    ).toBeInTheDocument();
});

it('leads to the payment while a fee is open, and does not say that a doctor will answer', () => {
    renderKit(<DoctorAnswer {...unpaid} />);

    expect(screen.getByRole('link', { name: /Pay .*200/ })).toHaveAttribute(
        'href',
        '/app/people/p1/doctor-chats/c1/pay',
    );
    expect(
        screen.queryByText('A doctor on duty will answer here'),
    ).not.toBeInTheDocument();
});

// Finding 68: who paid and hears nothing reads what became of the money. No hour is promised, and nothing is said to go back by itself.
describe('paid, and nobody answered in time', () => {
    it('says what was paid, that a doctor can still answer, and where to ask for the money', () => {
        renderKit(<DoctorAnswer {...latePaid()} />);

        expect(screen.getByText(/You paid 200৳ for this/)).toHaveTextContent(
            'A doctor can still answer',
        );
        expect(
            screen.getByRole('link', { name: 'Ask for your money back' }),
        ).toHaveAttribute('href', '/app/payments/k1');
    });

    it('says that the request is there, and where the answer comes', () => {
        renderKit(<DoctorAnswer {...latePaid({ isAsked: true })} />);

        expect(
            screen.getByText(/You asked for your money back/),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'See the payment' }),
        ).toHaveAttribute('href', '/app/payments/k1');
        expect(
            screen.queryByRole('link', { name: 'Ask for your money back' }),
        ).not.toBeInTheDocument();
    });

    it('tells somebody else who can ask, without a link that would lead nowhere', () => {
        renderKit(<DoctorAnswer {...latePaid({ paymentUrl: null })} />);

        expect(screen.getByText(/200৳ was paid for this/)).toHaveTextContent(
            'Only the person who paid can ask for the money back',
        );
        expect(
            screen.queryByRole('link', { name: /money back|payment/ }),
        ).not.toBeInTheDocument();
    });

    it('says nothing of money when nothing was paid', () => {
        renderKit(<DoctorAnswer {...doctorAnswer({ state: 'late' })} />);

        expect(screen.queryByText(/paid/)).not.toBeInTheDocument();
    });
});
