// What was sent to a doctor on duty (plan-WP-21, PA-77): waiting, late, the answer with the name and the number of the doctor.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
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

beforeEach(() =>
    setPageProps({ auth: { user: null } }, '/app/doctor-chats/c1'),
);

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the answer of a doctor, %s',
    (_name, look) => {
        it.each([
            ['waiting', doctorAnswer()],
            ['answered', answered],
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
