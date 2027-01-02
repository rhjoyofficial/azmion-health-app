// The pages of the list of misuse as the server gives them, for the tests.
import type { FraudPage, FraudRow, FraudSignalPage } from './types';

export const fraudRow = (change: Partial<FraudRow> = {}): FraudRow => ({
    id: 'f-1',
    signal: 'many_accounts_one_device',
    kind: null,
    status: 'open',
    amount: 9,
    times: 3,
    firstAt: '2027-06-01T04:50:00+06:00',
    lastAt: '2027-06-03T04:50:00+06:00',
    url: '/admin/fraud/f-1',
    ...change,
});

export const fraudPage = (change: Partial<FraudPage> = {}): FraudPage => ({
    rows: {
        data: [
            fraudRow(),
            fraudRow({
                id: 'f-2',
                signal: 'otp_flood',
                kind: 'number',
                amount: 21,
                times: 1,
                url: '/admin/fraud/f-2',
            }),
            fraudRow({
                id: 'f-3',
                signal: 'repeated_refunds',
                amount: 4,
                url: '/admin/fraud/f-3',
            }),
            fraudRow({
                id: 'f-4',
                signal: 'other',
                kind: 'nid_tries',
                amount: 1,
                url: '/admin/fraud/f-4',
            }),
        ],
        meta: { limit: 20, has_more: false, next_cursor: null },
        links: { next: null },
    },
    signals: [
        'many_accounts_one_device',
        'repeated_refunds',
        'coupon_abuse',
        'otp_flood',
        'other',
    ],
    ...change,
});

export const fraudSignalPage = (
    change: Partial<FraudSignalPage> = {},
): FraudSignalPage => ({
    line: {
        ...fraudRow(),
        isAboutDevice: true,
        network: null,
        facts: [{ key: 'accounts', value: 10 }],
    },
    people: [
        { name: 'Rahima Begum', household: 1 },
        { name: 'Karim Ali', household: 1 },
        { name: 'Jamal Mia', household: 2 },
    ],
    morePeople: 0,
    isOwnSide: false,
    isNobodyFound: false,
    decision: null,
    decideUrl: '/admin/fraud/f-1/decide',
    noteMin: 10,
    quietDays: 90,
    ...change,
});
