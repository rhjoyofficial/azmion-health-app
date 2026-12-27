// The record history page of plan-WP-09 decision 48 (roles, staff, rule data, areas, CMS entries):
// the subject named, the trail newest first from the reader (cursor mode), a Back link, both
// languages, Light and Night, axe clean; the empty trail says so.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type { AuditEntry } from '@/kit/data/audit-trail';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { RecordHistoryPageProps } from '@/types/admin-pages';
import RecordHistory from './history';

const entry: AuditEntry = {
    id: 'a1',
    occurred_at: '2026-12-19T10:30:00+06:00',
    action: 'role.permissions_changed',
    actor: { kind: 'user', label: 'Rafiq Hasan', role: 'ADM' },
    acting_for: null,
    reason: 'Operations need the roster',
    changes: [
        {
            field: 'added',
            kind: 'clear',
            before: null,
            after: 'shifts.roster.publish',
        },
    ],
};

function props(data: AuditEntry[] = [entry]): RecordHistoryPageProps {
    return {
        subject: { type: 'role', label: 'Operations staff' },
        history: {
            data,
            meta: { limit: 20, has_more: false, next_cursor: null },
            links: {},
        },
        actions: { back: '/admin/roles/r-ops' },
    };
}

const words = {
    en: {
        title: 'History of Operations staff',
        subject: 'Role',
        back: 'Back',
    },
    bn: {
        title: 'Operations staff-এর ইতিহাস',
        subject: 'দায়িত্ব',
        back: 'ফিরে যান',
    },
} as const;

beforeEach(() => {
    setAdminPage('/admin/roles/r-ops/history', {
        permissions: ['foundation.roles.manage'],
        name: 'Nadia Rahman',
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'record history, %s',
    (_name, look) => {
        it('names the record, shows the trail and has no axe violation', async () => {
            applyTheme(look.theme);
            const w = words[look.locale];
            const { container } = renderKit(<RecordHistory {...props()} />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', { level: 1, name: w.title }),
            ).toBeInTheDocument();
            // In the page: the menu's Roles item has the same glossary word in Bangla (plan-WP-09 step 4).
            expect(
                within(screen.getByRole('main')).getByText(w.subject),
            ).toBeInTheDocument();
            expect(screen.getByRole('link', { name: w.back })).toHaveAttribute(
                'href',
                '/admin/roles/r-ops',
            );
            expect(
                screen.getByText('Operations need the roster', {
                    exact: false,
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByText('Rafiq Hasan', { exact: false }),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('record history', () => {
    it('an empty trail says so', () => {
        renderKit(<RecordHistory {...props([])} />);

        expect(screen.getByText('No history yet')).toBeInTheDocument();
    });

    it.each([
        ['staff', 'Staff member'],
        ['rule_set', 'Rule data version'],
        ['area', 'Coverage area'],
        ['cms_entry', 'Website content'],
    ] as const)('names a %s subject', (type, label) => {
        renderKit(
            <RecordHistory
                {...props()}
                subject={{ type, label: 'Barguna Sadar' }}
            />,
        );

        expect(screen.getByText(label)).toBeInTheDocument();
    });
});

// F-4 (plan-WP-09 step 4): the actions of the five records have words in both languages
// (admin_common.action.<action>; RecordHistoryTest checks every action the server writes there).
describe('record history action words', () => {
    it.each([
        ['en', 'Permissions changed'],
        ['bn', 'অনুমতি বদলানো হয়েছে'],
    ] as const)('names the action in words, %s', (locale, words) => {
        renderKit(<RecordHistory {...props()} />, { locale });

        expect(screen.getByText(words)).toBeInTheDocument();
        expect(
            screen.queryByText('role permissions changed'),
        ).not.toBeInTheDocument();
    });

    it.each([
        ['staff.roles_changed', 'Roles changed'],
        ['rule_set.sent_back', 'Sent back for changes'],
        ['area.coverage_changed', 'Coverage changed'],
        ['cms.version_restored', 'Older version brought back'],
    ] as const)('names %s', (action, words) => {
        renderKit(<RecordHistory {...props([{ ...entry, action }])} />);

        expect(screen.getByText(words)).toBeInTheDocument();
    });

    it('falls back to the plain code words for an action with no words', () => {
        const error = vi
            .spyOn(console, 'error')
            .mockImplementation(() => undefined);
        renderKit(
            <RecordHistory
                {...props([{ ...entry, action: 'booking.created' }])}
            />,
        );

        expect(screen.getByText('booking created')).toBeInTheDocument();
        error.mockRestore();
    });
});

// WP-23: the fields of a video have words too; those of the other records show their name.
describe('record history field words', () => {
    it.each([
        ['en', 'Somebody speaks in it'],
        ['bn', 'কেউ কথা বলেন'],
    ] as const)('names the field in words, %s', (locale, words) => {
        const changes = [
            {
                field: 'has_speech',
                kind: 'clear' as const,
                before: null,
                after: true,
            },
        ];
        const { rerender } = renderKit(
            <RecordHistory
                {...props([{ ...entry, action: 'video.created', changes }])}
                subject={{ type: 'video', label: 'Sample video' }}
            />,
            { locale },
        );

        expect(screen.getByText(words)).toBeInTheDocument();
        expect(screen.queryByText('has_speech')).toBeNull();

        rerender(<RecordHistory {...props()} />);
        expect(screen.getByText('added')).toBeInTheDocument();
    });
});
