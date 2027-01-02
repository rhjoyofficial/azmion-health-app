// The home of the console (plan-WP-19 decision 1): the day of the doctor, what is not finished, and nothing for whoever has no day.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { WorkDay, WorkDayRow } from '@/types/work-pages';
import ConsoleHome from './home';

beforeEach(() => {
    setPageProps(
        {
            auth: {
                user: { id: 'u1', name: 'Morium Khatun' },
                permissions: [],
            },
            sidebar: 'expanded',
            sampleMode: false,
        },
        '/console',
    );
});

const row = (over: Partial<WorkDayRow>): WorkDayRow => ({
    patientName: 'Rahima Begum',
    patientAge: 36,
    patientSex: 'female',
    startsAt: '2027-01-15T09:00:00Z',
    endsAt: '2027-01-15T09:30:00Z',
    mode: 'video',
    label: 'follow_up',
    status: 'confirmed',
    hasForm: false,
    hasVoice: false,
    waitsForYes: false,
    asksAloud: false,
    cannotComeUrl: null,
    url: '/console/bookings/b1',
    consultStatus: 'waiting',
    workUrl: '/console/consults/c1/work',
    ...over,
});

const day = (over: Partial<WorkDay> = {}): WorkDay => ({
    serverNow: '2027-01-15T09:35:00Z',
    day: '2027-01-15',
    doctorId: 'd1',
    isApproved: true,
    chats: 0,
    today: {
        rows: [
            row({}),
            row({
                patientName: 'Karim Mia',
                startsAt: '2027-01-15T10:00:00Z',
                endsAt: '2027-01-15T10:30:00Z',
                url: '/console/bookings/b2',
                workUrl: '/console/consults/c2/work',
            }),
        ],
        hasMore: false,
    },
    unsigned: {
        rows: [
            {
                patientName: 'Salma Akter',
                endedAt: '2027-01-15T08:00:00Z',
                workUrl: '/console/consults/c0/work',
            },
        ],
        hasMore: false,
    },
    duty: null,
    ...over,
});

describe.each(['en', 'bn'] as const)('the day of a doctor, %s', (locale) => {
    it('shows who comes, who is next and what is not finished, with no axe violation', async () => {
        const { container } = renderKit(<ConsoleHome day={day()} />, {
            locale,
        });

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en' ? 'Today' : 'আজ',
        );
        const cards = screen.getAllByRole('article');
        expect(cards).toHaveLength(2);
        const next = locale === 'en' ? 'Next' : 'এরপর';
        // The time of the first is over: the second is next.
        expect(within(cards[0]!).queryByText(next)).toBeNull();
        expect(within(cards[1]!).getByText(next)).toBeInTheDocument();
        expect(screen.getByText('Salma Akter')).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });
});

describe('the home of the console', () => {
    it('leads to the workspace by a load of its own, and marks Home in the menu', () => {
        renderKit(<ConsoleHome day={day()} />);

        expect(
            screen.getByRole('link', {
                name: /^Finish now: the consult of Salma/,
            }),
        ).toHaveAttribute('href', '/console/consults/c0/work');
        expect(screen.getByRole('link', { current: 'page' })).toHaveAttribute(
            'href',
            '/console',
        );
    });

    it('has no link to a record that waits for the yes of the patient, and says so', () => {
        renderKit(
            <ConsoleHome
                day={day({
                    today: {
                        rows: [row({ waitsForYes: true, url: null })],
                        hasMore: false,
                    },
                })}
            />,
        );

        const card = within(screen.getByRole('article'));
        expect(card.getByRole('heading')).toHaveTextContent('Rahima Begum');
        expect(card.getAllByRole('link')).toHaveLength(1);
        expect(card.getByRole('link')).toHaveAttribute(
            'href',
            '/console/consults/c1/work',
        );
        expect(card.getByText('Has not agreed to you yet')).toBeInTheDocument();
    });

    it('shows nobody to a doctor who is not approved', () => {
        renderKit(
            <ConsoleHome
                day={day({
                    isApproved: false,
                    today: { rows: [], hasMore: false },
                    unsigned: { rows: [], hasMore: false },
                })}
            />,
        );

        expect(screen.queryByRole('article')).toBeNull();
        expect(
            screen.getByRole('link', { name: 'Open my application' }),
        ).toHaveAttribute('href', '/console/application');
    });

    it('says only that the person is signed in when the login has no day', () => {
        renderKit(<ConsoleHome day={null} />);

        expect(screen.getByText('You are signed in')).toBeInTheDocument();
    });
});
