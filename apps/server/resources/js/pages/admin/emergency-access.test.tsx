// The review of the emergency accesses (AD-30, plan-WP-19 decision 23).
import { router } from '@inertiajs/react';
import { fireEvent, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, pageOf, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type {
    EmergencyReviewRow,
    EmergencyReviewsPage,
} from '@/types/recording-pages';
import EmergencyAccesses from './emergency-access';
import AdminHome from './home';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const word = (key: string, values = {}) =>
    w('en', `recording_office.${key}`, values);

const row: EmergencyReviewRow = {
    accessId: 'a1',
    isOwn: false,
    doctor: 'Dr. Farhana Haque',
    role: 'duty_doctor',
    patient: 'Rahima Begum',
    place: 'critical_alert',
    reason: 'The patient fainted, I need the allergies.',
    openedAt: '2027-01-15T05:00:00Z',
    expiresAt: '2027-01-15T05:30:00Z',
    isLate: true,
    seen: { record: 1, prescriptions: 2, papers: 0 },
    reviewUrl: '/admin/emergency-access/a1/review',
};
const page: EmergencyReviewsPage = {
    accesses: pageOf([
        row,
        {
            ...row,
            accessId: 'a2',
            isOwn: true,
            patient: '',
            reason: '',
            isLate: false,
            reviewUrl: null,
        },
        {
            ...row,
            accessId: 'a3',
            doctor: 'Dr. Karim',
            isLate: false,
            reviewUrl: null,
        },
    ]),
    severities: ['near_miss', 'low', 'moderate', 'severe', 'death'],
    noteMin: 20,
    noteMax: 2000,
};
const open = () =>
    fireEvent.click(
        screen.getAllByRole('button', {
            name: word('emergency.review_of', { doctor: row.doctor }),
        })[0]!,
    );
const pick = (name: string) =>
    fireEvent.click(screen.getByRole('radio', { name: word(name) }));
const save = () =>
    fireEvent.click(
        screen.getByRole('button', { name: word('emergency.save') }),
    );

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Lead' }, permissions: [] } });
});

describe('the emergency accesses', () => {
    it('says what was opened, what is late and what somebody else must look at', () => {
        renderKit(<EmergencyAccesses {...page} />, { locale: 'en' });

        expect(
            screen.getAllByText(
                word('emergency.seen_line', {
                    record: 1,
                    prescriptions: 2,
                    papers: 0,
                }),
            ).length,
        ).toBeGreaterThan(0);
        expect(
            screen.getAllByText(word('emergency.late')).length,
        ).toBeGreaterThan(0);
        expect(
            screen.getAllByText(word('emergency.own')).length,
        ).toBeGreaterThan(0);
        expect(
            screen.getAllByText(word('emergency.still_open')).length,
        ).toBeGreaterThan(0);
    });

    it('saves that it was right without a word more', () => {
        renderKit(<EmergencyAccesses {...page} />, { locale: 'en' });
        open();
        pick('emergency.outcome.justified');
        save();

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe(row.reviewUrl);
        expect(post.mock.calls[0]?.[1]).toEqual({
            outcome: 'justified',
            severity: null,
            note: null,
        });
    });

    it('asks why, and how bad, before an incident is made', () => {
        renderKit(<EmergencyAccesses {...page} />, { locale: 'en' });
        open();
        pick('emergency.outcome.needs_followup');
        save();
        expect(
            screen.getByText(word('error.emergency_note')),
        ).toBeInTheDocument();

        fireEvent.change(
            screen.getByRole('textbox', { name: word('emergency.note') }),
            { target: { value: 'The allergies were not needed.' } },
        );
        save();
        expect(
            screen.getByText(word('error.emergency_severity')),
        ).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();

        fireEvent.click(
            screen.getByRole('radio', {
                name: w('en', 'incident.severity.low'),
            }),
        );
        save();
        expect(post.mock.calls[0]?.[1]).toEqual({
            outcome: 'needs_followup',
            severity: 'low',
            note: 'The allergies were not needed.',
        });
    });

    it.each(LOOKS.map((look) => [lookName(look), look] as const))(
        'has no fault for a screen reader, %s',
        async (_name, { locale, theme }) => {
            applyTheme(theme);
            const { container } = renderKit(<EmergencyAccesses {...page} />, {
                locale,
            });
            fireEvent.click(
                screen.getAllByRole('button', {
                    name: w(locale, 'recording_office.emergency.review_of', {
                        doctor: row.doctor,
                    }),
                })[0]!,
            );
            await expectNoAxeViolations(container);
        },
    );
});

it('stands on the admin home in red while one is late', () => {
    renderKit(
        <AdminHome
            roles={[{ code: 'ADM', name: 'Admin' }]}
            activeRole="ADM"
            actions={{ setActiveRole: '/admin/active-role' }}
            lateEmergencies={{ count: 2, url: '/admin/emergency-access' }}
        />,
        { locale: 'en' },
    );

    expect(
        screen.getByText(word('emergency.home', { count: 2 })),
    ).toBeInTheDocument();
    expect(
        screen.getByRole('link', { name: word('emergency.review') }),
    ).toHaveAttribute('href', '/admin/emergency-access');
});
