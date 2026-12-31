// The audit log as the server gives it, for the tests and the pictures.
import type { AuditPage, AuditRow, RecordingViewsPage } from './types';

export const auditRow = (change: Partial<AuditRow> = {}): AuditRow => ({
    id: 'a-1',
    occurredAt: '2027-01-15T06:00:00.000Z',
    action: 'setting.changed',
    actor: { kind: 'user', id: 'u-1', label: 'Nadia Office', role: 'OPS' },
    thing: { kind: 'settings', id: '0194b3a0-0000-7000-8000-0000000000b1' },
    reason: 'The new price list',
    hasReason: true,
    changes: [
        { field: 'status', kind: 'clear', before: 'old', after: 'new' },
        { field: 'phone', kind: 'hidden', before: null, after: null },
    ],
    ...change,
});

const patientRow = auditRow({
    id: 'a-2',
    action: 'booking.cancelled',
    actor: { kind: 'patient', id: null, label: null, role: null },
    thing: { kind: 'bookings', id: '0194b3a0-0000-7000-8000-0000000000b2' },
    reason: null,
    hasReason: false,
    changes: [],
});

const personRow = auditRow({
    id: 'a-3',
    action: 'person.updated',
    actor: { kind: 'system', id: null, label: null, role: null },
    thing: { kind: 'persons', id: null },
    reason: null,
    hasReason: false,
    changes: [],
});

export const auditPage = (change: Partial<AuditPage> = {}): AuditPage => ({
    rows: {
        data: [auditRow(), patientRow, personRow],
        meta: { limit: 50, has_more: false, next_cursor: null },
        links: { next: null },
    },
    asked: {
        from: '2027-01-01',
        to: '2027-01-31',
        actor: null,
        actorName: null,
        action: null,
        kind: null,
        id: null,
    },
    isOver: false,
    needsReason: false,
    mostDays: 31,
    kinds: ['bookings', 'settings'],
    staff: [{ id: 'u-9', name: 'Ada Admin' }],
    searchUrl: '/admin/audit/search',
    ...change,
});

export const viewsPage = (
    change: Partial<RecordingViewsPage> = {},
): RecordingViewsPage => ({
    month: '2027-01',
    previousUrl: '/admin/recording-views?month=2026-12',
    nextUrl: null,
    rows: {
        data: [
            {
                staff: 'Nadia Office',
                basis: 'complaint',
                views: 4,
                recordings: 2,
                undecided: 3,
            },
        ],
    },
    beforeUrl: null,
    moreUrl: '/admin/recording-views?month=2027-01&page=2',
    ...change,
});
