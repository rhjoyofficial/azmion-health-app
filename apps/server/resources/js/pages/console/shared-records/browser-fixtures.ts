// What the two browser tests of these pages share: a signed-in doctor, sample patients with long
// names, and a made-up lab report that is drawn here. Test files only: no page imports this.
import type {
    SharedItemPageProps,
    SharedPersonPageProps,
    SharedRecordsIndexPageProps,
    SignedPage,
    VaultList,
} from '@/types/vault-pages';

export const shared = '/console/shared-records';

/** The shared props of a signed-in doctor (SharedUiProps). */
export function doctor(): Record<string, unknown> {
    return {
        auth: {
            user: { id: 'u-doc', name: 'Dr. Sadia Islam' },
            permissions: ['vault.records.read'],
        },
        sidebar: 'expanded',
        sampleMode: false,
        sessionTimeout: {
            idleMinutes: 30,
            warnBeforeSeconds: 120,
            keepaliveUrl: '/session/keepalive',
            signOutUrl: '/console/sign-out',
        },
        errors: {},
    };
}

export function listOf<T>(data: T[], next = false): VaultList<T> {
    return {
        data,
        meta: {
            limit: 20,
            has_more: next,
            next_cursor: next ? 'next-1' : null,
        },
        links: { next: next ? '?cursor=next-1' : null },
    };
}

export const people: SharedRecordsIndexPageProps = {
    people: listOf(
        (
            [
                ['Kamal Hossain', 1, '2026-12-25T10:30:00Z'],
                ['মোছাম্মৎ রহিমা খাতুন চৌধুরী', 6, '2026-12-27T04:00:00Z'],
                ['Farid Ahmed', 2, '2026-12-28T12:15:00Z'],
                ['আলহাজ্ব মোহাম্মদ ফরিদ উদ্দিন আহমেদ', 12, '2026-12-30T04:00:00Z'],
                ['Nusrat Jahan Tasnim', 3, '2027-01-02T17:59:00Z'],
                ['Shirin Akter', 1, '2027-01-20T04:00:00Z'],
            ] as const
        ).map(([name, itemCount, endsAt], index) => ({
            name,
            itemCount,
            endsAt,
            url: `${shared}/p${index + 1}`,
        })),
        true,
    ),
    mayRead: true,
    withdrawn: [],
};

export const person: SharedPersonPageProps = {
    personName: 'মোছাম্মৎ রহিমা খাতুন চৌধুরী',
    items: listOf(
        (
            [
                ['report', 'Blood test (CBC, ESR)', '2026-12-01', 3],
                ['image', 'X-ray of the left hand', '2026-11-20', 1],
                [
                    'prescription',
                    'ডা. আনোয়ার হোসেনের প্রেসক্রিপশন, জ্বর ও শ্বাসকষ্টের জন্য',
                    '2026-11-18',
                    2,
                ],
                ['lab_result', 'HbA1c', '2026-10-30', 1],
                ['discharge', 'ব্রাহ্মণবাড়িয়া সদর হাসপাতালের ছাড়পত্র', '2026-08-09', 5],
                ['other', 'Vaccination card', '2024-02-11', 1],
            ] as const
        ).map(([kind, title, occurredOn, pageCount], index) => ({
            kind,
            title,
            occurredOn,
            pageCount,
            url: `${shared}/p2/items/i${index + 1}`,
        })),
        true,
    ),
    backUrl: shared,
};

const rows = [
    ['Haemoglobin', '10.8 g/dL', '12.0 to 15.0'],
    ['WBC count', '7,400 /cmm', '4,000 to 11,000'],
    ['Neutrophils', '62 %', '40 to 75'],
    ['Lymphocytes', '30 %', '20 to 45'],
    ['Platelets', '245,000 /cmm', '150,000 to 450,000'],
    ['ESR', '28 mm', '0 to 20'],
    ['RBC count', '4.1 m/cmm', '3.8 to 4.8'],
    ['MCV', '79 fL', '83 to 101'],
];

/** One page of a made-up report, A4, as a picture that needs no server. */
function drawn(page: number, total: number): string {
    const line = (
        y: number,
        [name, value, range]: string[],
        weight = '400',
    ) => `
        <text x="120" y="${y}" font-weight="${weight}">${name}</text>
        <text x="640" y="${y}" font-weight="${weight}">${value}</text>
        <text x="980" y="${y}" font-weight="${weight}">${range}</text>
        <line x1="120" y1="${y + 26}" x2="1294" y2="${y + 26}" stroke="#d5dbe0"/>`;
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="1414" height="2000" viewBox="0 0 1414 2000" font-family="Arial" font-size="34" fill="#1f2a33">
        <rect width="1414" height="2000" fill="#fdfdfb"/>
        <text x="120" y="170" font-size="54" font-weight="700">SAMPLE DIAGNOSTIC CENTRE</text>
        <text x="120" y="225" font-size="30">Made-up report for a test. Not a real patient.</text>
        <rect x="120" y="265" width="1174" height="5" fill="#0f7b71"/>
        <text x="120" y="340">Complete blood count</text>
        <text x="980" y="340">Page ${page} of ${total}</text>
        ${line(450, ['Test', 'Result', 'Normal range'], '700')}
        ${rows.map((row, index) => line(540 + index * 90, row)).join('')}
        <text x="120" y="1840" font-size="30">Signature: sample</text>
    </svg>`;

    return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`;
}

export const drawnPages = (count: number): SignedPage[] =>
    Array.from({ length: count }, (_, index) => ({
        page: index + 1,
        width: 1414,
        height: 2000,
        url: drawn(index + 1, count),
    }));

export const paper: SharedItemPageProps = {
    personName: person.personName,
    kind: 'report',
    title: 'Blood test (CBC, ESR)',
    occurredOn: '2026-12-01',
    pages: drawnPages(3),
    linkMinutes: 5,
    values: [],
    secondsLeft: 24 * 3600,
    backUrl: `${shared}/p2`,
};
