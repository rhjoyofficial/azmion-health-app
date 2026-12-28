// The message log as the server gives it, for the tests and the pictures.
import type { MessageLogPage, MessageLogRow } from './types';

export const logRow = (change: Partial<MessageLogRow> = {}): MessageLogRow => ({
    id: 'm-1',
    at: '2027-01-15T12:00:00+06:00',
    channel: 'sms',
    template: 'booking.confirmed',
    name: 'Booking confirmed',
    to: '01XXXXXX123',
    is_receiver_erased: false,
    status: 'delivered',
    reason: null,
    parts: 1,
    ...change,
});

export const logPage = (
    change: Partial<MessageLogPage> = {},
): MessageLogPage => ({
    rows: {
        data: [
            logRow(),
            logRow({
                id: 'm-2',
                template: 'otp.number_limit',
                name: 'Too many codes asked for one number',
                status: 'skipped',
                reason: 'number_limit',
                parts: null,
            }),
            logRow({
                id: 'm-3',
                to: null,
                status: 'unknown',
                reason: 'after_unknown_too_late',
            }),
            logRow({
                id: 'm-4',
                channel: 'email',
                status: 'failed',
                reason: 'smtp_said_no',
                parts: null,
            }),
            logRow({
                id: 'm-5',
                to: null,
                is_receiver_erased: true,
                status: 'skipped',
                reason: 'too_late',
                parts: null,
            }),
        ],
        meta: { limit: 20, has_more: true, next_cursor: 'c2' },
        links: { next: '/admin/message-log?cursor=c2' },
    },
    searchedFor: null,
    isSearchOver: false,
    statuses: ['queued', 'sent', 'delivered', 'failed', 'unknown', 'skipped'],
    templates: [{ key: 'booking.confirmed', name: 'Booking confirmed' }],
    // The last one has the longest words.
    reasons: ['too_late', 'number_limit', 'nobody_to_ask'],
    searchUrl: '/admin/message-log/search',
    allUrl: '/admin/message-log',
    ...change,
});
