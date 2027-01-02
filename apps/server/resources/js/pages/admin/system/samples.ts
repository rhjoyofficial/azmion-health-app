// The page of our services for the tests: the call server is down, the mail had one bad look.
import type { AlarmRow, SystemPage } from './types';

export const openAlarm = (change: Partial<AlarmRow> = {}): AlarmRow => ({
    id: 'a-1',
    service: 'calls',
    detail: 'cURL error 7: Connection refused',
    startedAt: '2027-06-01T03:02:00+06:00',
    endedAt: null,
    toldAt: '2027-06-01T03:34:00+06:00',
    told: [
        { who: 'Admin One', way: 'app', hasGone: true, times: 2 },
        { who: 'Admin One', way: 'mail', hasGone: true, times: 2 },
        { who: '+88019*****01', way: 'sms', hasGone: false, times: 2 },
    ],
    seenAt: null,
    seenBy: null,
    seenUrl: '/admin/system/alarms/a-1/seen',
    ...change,
});

export const systemPage = (change: Partial<SystemPage> = {}): SystemPage => ({
    services: [
        {
            service: 'calls',
            state: 'red',
            since: '2027-06-01T03:02:00+06:00',
            detail: 'cURL error 7: Connection refused',
        },
        {
            service: 'mail',
            state: 'once',
            since: null,
            detail: 'Cannot reach mail:25',
        },
        { service: 'storage', state: 'unknown', since: null, detail: null },
        { service: 'database', state: 'well', since: null, detail: null },
    ],
    backups: [
        {
            part: 'backup_database',
            state: 'well',
            since: null,
            lastGoodAt: '2027-06-01T02:30:00+06:00',
        },
        {
            part: 'backup_restore',
            state: 'red',
            since: '2027-05-31T02:30:00+06:00',
            lastGoodAt: null,
        },
    ],
    isWatching: true,
    watchedAt: '2027-06-01T03:40:00+06:00',
    repeatMinutes: 30,
    open: [openAlarm()],
    rows: {
        data: [
            openAlarm({
                id: 'a-0',
                service: 'mail',
                startedAt: '2027-05-30T11:00:00+06:00',
                endedAt: '2027-05-30T11:09:00+06:00',
                told: [],
                seenAt: '2027-05-30T11:05:00+06:00',
                seenBy: 'Admin Two',
                seenUrl: null,
            }),
        ],
        meta: { limit: 20, has_more: false, next_cursor: null },
        links: { next: null },
    },
    ...change,
});
