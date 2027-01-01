// The page of deletions as the server gives it, for the tests and the pictures.
import type { DeletionRule, DeletionRun, DeletionsPage } from './types';

export const deletionRun = (
    change: Partial<DeletionRun> = {},
): DeletionRun => ({
    id: 'r-1',
    status: 'done',
    reason: null,
    startedAt: '2027-06-01T02:00:00+06:00',
    due: 12,
    held: 0,
    deleted: 12,
    releasedAt: null,
    releasedByName: null,
    releaseReason: null,
    releaseUrl: null,
    ...change,
});

export const deletionRule = (
    change: Partial<DeletionRule> = {},
): DeletionRule => ({
    rule: 'foundation.devices',
    keeps: 365,
    unit: 'days',
    dueNext: 3,
    heldNext: 0,
    last: deletionRun(),
    ...change,
});

export const stoppedRule = (change: Partial<DeletionRun> = {}): DeletionRule =>
    deletionRule({
        rule: 'calls.recording_views',
        keeps: 5,
        unit: 'years',
        dueNext: 5400,
        heldNext: 2,
        last: deletionRun({
            id: 'r-2',
            status: 'stopped',
            reason: 'brake_rows',
            due: 5400,
            held: 2,
            deleted: 0,
            releaseUrl: '/admin/deletions/runs/r-2/release',
            ...change,
        }),
    });

export const deletionsPage = (
    change: Partial<DeletionsPage> = {},
): DeletionsPage => ({
    rules: [
        deletionRule(),
        stoppedRule(),
        deletionRule({
            rule: 'calls.quality',
            dueNext: 0,
            last: deletionRun({
                id: 'r-3',
                status: 'failed',
                reason: 'error',
                deleted: 4,
            }),
        }),
        deletionRule({
            rule: 'core.health_record',
            keeps: 5,
            unit: 'years',
            last: null,
        }),
        deletionRule({
            rule: 'foundation.former_logins',
            keeps: 5,
            unit: 'years',
            last: null,
        }),
        deletionRule({
            rule: 'admin.incidents',
            keeps: 5,
            unit: 'years',
            last: null,
        }),
        deletionRule({
            rule: 'booking.assist_sessions',
            keeps: 5,
            unit: 'years',
            last: null,
        }),
        deletionRule({
            rule: 'services.partner_places',
            keeps: 5,
            unit: 'years',
            last: null,
        }),
    ],
    rows: {
        data: [
            {
                id: 'd-1',
                at: '2027-06-01T02:00:04+06:00',
                kind: 'device_sessions',
                recordId: '01973a00-0000-7000-8000-000000000001',
                method: 'deleted',
                rule: 'retention.device_sessions.days_after_revoke',
                ruleValue: '365',
                files: 0,
            },
            {
                id: 'd-2',
                at: '2027-05-30T11:10:00+06:00',
                kind: 'users',
                recordId: '01973a00-0000-7000-8000-000000000002',
                method: 'tombstoned',
                rule: 'accounts.deletion',
                ruleValue: '60',
                files: 2,
            },
        ],
        meta: { limit: 20, has_more: false, next_cursor: null },
        links: { next: null },
    },
    kinds: ['device_sessions', 'users'],
    ruleKeys: [
        'accounts.deletion',
        'retention.device_sessions.days_after_revoke',
    ],
    nextNight: '2027-06-02T02:00:00+06:00',
    reasonMin: 10,
    ...change,
});
