// The props of the WP-18a pages (those of 18b stand in vault-value-pages.ts) in every state the plan names (plan-WP-18 decision 60), for the page
// builders and their tests. The person is Rahima (p1); every name and paper is made up. Test files
// only: no page imports this.
//
// Loading and error are states of the request, not of the props: Inertia still shows the props of the
// page before. So an example says what the server answered (`status`), what the request is doing
// (`request`), and what came back with a refusal (`errors` as Inertia shares them, `problem` for a
// JSON call of the upload). A 404 has no props: the app's own page for it is shown.
import type {
    ShareableDoctors,
    SignedPage,
    UploadOpened,
    UploadOriginalKept,
    UploadPageKept,
    VaultItemOwnSide,
    VaultItemPageProps,
    VaultList,
    VaultPageComponents,
} from '@/types/vault-pages';
import { stepUp } from './accounts';

export type PageExample<Props> =
    | {
          status: 200;
          props: Props;
          request: 'done' | 'loading' | 'failed';
          errors?: Record<string, string>;
          problem?: { status: number; code: string; detail: string };
          /** The links are this old: the page must have asked for fresh ones. */
          minutesOpen?: number;
      }
    | { status: 404; props: null };

const notFound = { status: 404, props: null } as const;

const done = <Props>(props: Props) =>
    ({ status: 200, props, request: 'done' }) as const;
const loading = <Props>(props: Props) =>
    ({ status: 200, props, request: 'loading' }) as const;
const failed = <Props>(props: Props) =>
    ({ status: 200, props, request: 'failed' }) as const;

const personName = 'Rahima Begum';
const vault = '/app/people/p1/vault';
const shared = '/console/shared-records';

/** One page of a list as ListQuery sends it; `next` = there is another one. */
function list<T>(path: string, data: T[], next = false): VaultList<T> {
    return {
        data,
        meta: {
            limit: 20,
            has_more: next,
            next_cursor: next ? 'next-1' : null,
        },
        links: { next: next ? `${path}?cursor=next-1` : null },
    };
}

/** Signed links as FileStore::link() makes them. */
function pictures(
    surface: 'app' | 'console',
    count: number,
    signature = 'a1b2c3',
): SignedPage[] {
    return Array.from({ length: count }, (_, index) => ({
        page: index + 1,
        width: 1414,
        height: 2000,
        url: `/${surface}/vault/files/f${index + 1}?expires=1797508800&signature=${signature}`,
    }));
}

const bloodTest = {
    kind: 'report',
    title: 'Blood test',
    occurredOn: '2026-12-01',
} as const;
const xray = {
    kind: 'image',
    title: 'X-ray of the left hand',
    occurredOn: '2026-11-20',
} as const;
const discharge = {
    kind: 'discharge',
    title: 'Hospital paper',
    occurredOn: '2026-08-09',
} as const;

// ---------------------------------------------------------------- Patient: the list

const readerIndex: VaultPageComponents['patient/vault/index'] = {
    personName,
    barName: null,
    items: list(
        vault,
        [
            { ...bloodTest, pageCount: 3, url: `${vault}/items/i1` },
            { ...xray, pageCount: 1, url: `${vault}/items/i2` },
        ],
        true,
    ),
    addUrl: null,
    timelineUrl: `${vault}/timeline`,
    valuesUrl: `${vault}/values`,
    alertUrl: null,
    familyUrl: null,
};

const index: VaultPageComponents['patient/vault/index'] = {
    ...readerIndex,
    addUrl: `${vault}/add`,
    own: {
        shareLine: { doctorsNow: 2, lastSharedAt: '2026-12-20T04:00:00Z' },
        sharesUrl: `${vault}/shares`,
        withdrawn: [],
    },
};

// ---------------------------------------------------------------- Patient: one paper

const readerItem: VaultItemPageProps = {
    personName,
    barName: null,
    ...bloodTest,
    pages: pictures('app', 3),
    linkMinutes: 5,
    mayDownload: false,
    values: [],
    backUrl: vault,
};

const itemOwnSide: VaultItemOwnSide = {
    uploadedByName: personName,
    original: {
        url: '/app/vault/files/f9?expires=1797508800&signature=d4e5f6',
    },
    duplicateOf: null,
    change: {
        version: '1',
        updateUrl: `${vault}/items/i1`,
        deleteUrl: `${vault}/items/i1`,
    },
    hide: {
        itemId: 'i1',
        hideUrl: '/app/people/p1/hidden-items',
        showAgainUrl: null,
    },
    valuesUrl: `${vault}/values?item=i1`,
    shareUrl: `${vault}/shares/new?item=i1`,
    stepUp,
    problem: null,
};

/** The page of the own side, with a change to its group `own`. */
function ownItem(over: Partial<VaultItemOwnSide> = {}): VaultItemPageProps {
    return {
        ...readerItem,
        mayDownload: true,
        own: { ...itemOwnSide, ...over },
    };
}

// ---------------------------------------------------------------- Patient: add a paper

const add: VaultPageComponents['patient/vault/add'] = {
    personName,
    barName: null,
    rules: {
        accept: ['application/pdf', 'image/jpeg', 'image/png'],
        originalMb: 20,
        targetBytes: 512_000,
        minEdgePx: 900,
        maxPages: 20,
        pdfOriginalMb: 10,
    },
    openUrl: `${vault}/uploads`,
    saveUrl: `${vault}/items`,
    backUrl: vault,
};

/** The JSON answer of `openUrl`, for an upload made from a PDF. */
export const uploadOpened: UploadOpened = {
    uploadId: 'up1',
    pagesUrl: `${vault}/uploads/up1/pages`,
    originalUrl: `${vault}/uploads/up1/original`,
    abandonUrl: `${vault}/uploads/up1`,
};

/** The JSON answers of `pagesUrl` and `originalUrl`, for a first POST and a second one alike. */
export const uploadPageKept: UploadPageKept = { page: 1 };
export const uploadOriginalKept: UploadOriginalKept = { kept: true };

// ---------------------------------------------------------------- Patient: the timeline

const timeline: VaultPageComponents['patient/vault/timeline'] = {
    personName,
    barName: null,
    entries: list(
        `${vault}/timeline`,
        [
            {
                kind: 'report',
                title: bloodTest.title,
                occurredOn: bloodTest.occurredOn,
                url: `${vault}/items/i1`,
            },
            {
                kind: 'consult',
                title: 'Consultation',
                occurredOn: '2026-11-21',
                url: null,
            },
        ],
        true,
    ),
    backUrl: vault,
};

// ---------------------------------------------------------------- Patient: shares

const shareWindow = { presetHours: [24, 72, 168, 720], maxHours: 720 };

const shares: VaultPageComponents['patient/vault/shares'] = {
    personName,
    barName: null,
    live: [
        {
            doctorName: 'Dr. Anwar Hossain',
            doctorNumber: 'SAMPLE-1001',
            endsAt: '2026-12-27T04:00:00Z',
            papers: [
                {
                    title: bloodTest.title,
                    sharedByName: personName,
                    startedAt: '2026-12-20T04:00:00Z',
                    stopUrl: `${vault}/shares/g1`,
                    extendUrl: `${vault}/shares/g1/extend`,
                },
                {
                    title: xray.title,
                    sharedByName: personName,
                    startedAt: '2026-12-20T04:00:00Z',
                    stopUrl: `${vault}/shares/g2`,
                    extendUrl: `${vault}/shares/g2/extend`,
                },
            ],
            stopAllUrl: `${vault}/shares/doctors/d1`,
        },
    ],
    ended: [
        {
            doctorName: 'Dr. Selina Akter',
            doctorNumber: 'SAMPLE-1003',
            // The second paper was deleted since.
            titles: [xray.title, null],
            sharedByName: personName,
            startedAt: '2026-12-10T04:00:00Z',
            endedAt: '2026-12-10T04:01:00Z',
        },
    ],
    shareWindow,
    now: '2026-12-24T06:00:00+00:00',
    newUrl: `${vault}/shares/new`,
    backUrl: vault,
};

const shareNew: VaultPageComponents['patient/vault/share-new'] = {
    personName,
    barName: null,
    chosen: { id: 'i1', ...bloodTest },
    items: list(`${vault}/shares/new`, [
        { id: 'i1', ...bloodTest },
        { id: 'i2', ...xray },
        { id: 'i3', ...discharge },
    ]),
    maxItems: 20,
    shareWindow,
    now: '2026-12-24T06:00:00+00:00',
    searchUrl: `${vault}/shares/doctors`,
    shareUrl: `${vault}/shares`,
    backUrl: `${vault}/shares`,
};

/** The JSON answer of `searchUrl`: two doctors of one name. */
export const doctorsFound: ShareableDoctors = {
    data: [
        {
            id: 'd1',
            name: 'Dr. Anwar Hossain',
            bmdcNumber: 'SAMPLE-1001',
            readsUrl: `${vault}/shares/doctors/d1`,
        },
        {
            id: 'd2',
            name: 'Dr. Anwar Hossain',
            bmdcNumber: 'SAMPLE-1002',
            readsUrl: `${vault}/shares/doctors/d2`,
        },
    ],
};

// ---------------------------------------------------------------- Console: shared with me

const people: VaultPageComponents['console/shared-records/index'] = {
    people: list(shared, [
        {
            name: 'Kamal Hossain',
            itemCount: 1,
            endsAt: '2026-12-25T10:30:00Z',
            url: `${shared}/p3`,
        },
        {
            name: personName,
            itemCount: 2,
            endsAt: '2026-12-27T04:00:00Z',
            url: `${shared}/p1`,
        },
    ]),
    mayRead: true,
    withdrawn: [],
};

const sharedPerson: VaultPageComponents['console/shared-records/person'] = {
    personName,
    items: list(`${shared}/p1`, [
        { ...bloodTest, pageCount: 3, url: `${shared}/p1/items/i1` },
        { ...xray, pageCount: 1, url: `${shared}/p1/items/i2` },
    ]),
    backUrl: shared,
};

const sharedItem: VaultPageComponents['console/shared-records/item'] = {
    personName,
    ...bloodTest,
    pages: pictures('console', 3),
    values: [],
    linkMinutes: 5,
    secondsLeft: 24 * 3600,
    backUrl: `${shared}/p1`,
};

// ---------------------------------------------------------------- Every page, every state

/** Their examples stand in vault-value-pages.ts. */
type PageOf18b =
    | 'patient/vault/values'
    | 'patient/vault/value-history'
    | 'patient/vault/alert'
    | 'console/critical-alerts/index'
    | 'console/critical-alerts/show';

export const vaultPageStates = {
    'patient/vault/index': {
        full: done(index),
        empty: done({
            ...index,
            items: list(vault, []),
            own: {
                shareLine: null,
                sharesUrl: `${vault}/shares`,
                withdrawn: [],
            },
        }),
        loading: loading(index),
        error: failed(index),
        noRight: notFound,
        // Every share has ended; the last one began less than 7 days ago.
        expired: done({
            ...index,
            own: {
                shareLine: {
                    doctorsNow: 0,
                    lastSharedAt: '2026-12-20T04:00:00Z',
                },
                sharesUrl: `${vault}/shares`,
                withdrawn: [],
            },
        }),
        caregiver: done({ ...readerIndex, addUrl: `${vault}/add` }),
        familyAdult: done({ ...readerIndex, familyUrl: '/app/family' }),
        // One letter in the search: the word itself is not in the answer.
        badSearch: {
            ...failed(index),
            errors: { search: 'Type 2 to 60 characters.' },
        },
    },
    'patient/vault/item': {
        full: done(ownItem()),
        // A paper without a picture, written by another module.
        empty: done({ ...ownItem({ original: null }), pages: [] }),
        loading: loading(ownItem()),
        error: failed(ownItem()),
        noRight: notFound,
        // The links are too old: the page asks for `pages` again.
        expired: { ...done(ownItem()), minutesOpen: 6 },
        caregiver: done({ ...readerItem, mayDownload: true }),
        familyAdult: done(readerItem),
        hidden: done(
            ownItem({
                hide: {
                    itemId: 'i1',
                    hideUrl: null,
                    showAgainUrl: '/app/people/p1/hidden-items/r1',
                },
                shareUrl: null,
            }),
        ),
        originalNotKept: done(ownItem({ original: { url: null } })),
        originalWaits: done(
            ownItem({ original: { url: null, check: 'waiting' } }),
        ),
        originalRefused: done(
            ownItem({ original: { url: null, check: 'refused' } }),
        ),
        looksTheSame: done(
            ownItem({
                duplicateOf: {
                    title: 'Blood test, first copy',
                    url: `${vault}/items/i4`,
                },
            }),
        ),
        madeByDoctor: done({
            ...ownItem({ original: null, uploadedByName: null, change: null }),
            kind: 'consult_note',
            title: 'Consultation note',
        }),
    },
    'patient/vault/add': {
        full: done(add),
        loading: loading(add),
        error: {
            ...failed(add),
            problem: {
                status: 422,
                code: 'image_unreadable',
                detail: 'This picture cannot be read. Choose another one.',
            },
        },
        noRight: notFound,
        // The upload was open for more than a day.
        expired: {
            ...failed(add),
            problem: {
                status: 409,
                code: 'upload_closed',
                detail: 'This upload has ended. Start again from the file.',
            },
        },
    },
    'patient/vault/timeline': {
        full: done(timeline),
        empty: done({ ...timeline, entries: list(`${vault}/timeline`, []) }),
        loading: loading(timeline),
        error: failed(timeline),
        noRight: notFound,
    },
    'patient/vault/shares': {
        full: done(shares),
        empty: done({ ...shares, live: [], ended: [] }),
        loading: loading(shares),
        error: failed(shares),
        // A caregiver and a family adult too: this page is for the own side.
        noRight: notFound,
        expired: done({ ...shares, live: [] }),
    },
    'patient/vault/share-new': {
        full: done(shareNew),
        empty: done({
            ...shareNew,
            chosen: null,
            items: list(`${vault}/shares/new`, []),
        }),
        loading: loading(shareNew),
        error: {
            ...failed(shareNew),
            errors: {
                form: 'Your PIN was reset recently. You can do this in 42 minutes.',
            },
        },
        noRight: notFound,
    },
    'console/shared-records/index': {
        full: done(people),
        empty: done({ people: list(shared, []), mayRead: true, withdrawn: [] }),
        // The doctor is not approved now: nothing says who shares, or whether anybody does.
        mayNotRead: done({
            people: list(shared, []),
            mayRead: false,
            withdrawn: [],
        }),
        loading: loading(people),
        error: failed(people),
        noRight: notFound,
        // One of the two shares has ended: its patient is gone, and nothing says so.
        expired: done({
            people: list(shared, people.people.data.slice(1)),
            mayRead: true,
            withdrawn: [],
        }),
    },
    'console/shared-records/person': {
        full: done(sharedPerson),
        loading: loading(sharedPerson),
        error: failed(sharedPerson),
        noRight: notFound,
        expired: notFound,
    },
    'console/shared-records/item': {
        full: done(sharedItem),
        empty: done({ ...sharedItem, pages: [] }),
        loading: loading(sharedItem),
        error: failed(sharedItem),
        noRight: notFound,
        expired: notFound,
    },
} satisfies {
    [Page in Exclude<keyof VaultPageComponents, PageOf18b>]: Record<
        string,
        PageExample<VaultPageComponents[Page]>
    >;
};

const personalKeys = [
    'title',
    'titles',
    'name',
    'personName',
    'barName',
    'doctorName',
    'sharedByName',
    'uploadedByName',
];

/** Every title of a paper and every name in the props of a page, each once. */
export function personalWords(value: unknown, key = ''): string[] {
    if (typeof value === 'string') {
        return personalKeys.includes(key) ? [value] : [];
    }

    if (value === null || typeof value !== 'object') {
        return [];
    }

    return [
        ...new Set(
            Object.entries(value).flatMap(([name, inner]) =>
                personalWords(inner, Array.isArray(value) ? key : name),
            ),
        ),
    ];
}

/**
 * What is wrong with the document titles of one page, seen in several states: it is one fixed word for
 * the kind of page, and holds no name and no title (the head of types/vault-pages.d.ts).
 */
export function titleProblems(
    seen: { state: string; props: unknown; title: string }[],
): string[] {
    return seen.flatMap(({ state, props, title }) => {
        if (title.trim() === '') {
            return [`${state}: no document title`];
        }

        const held = personalWords(props)
            .filter((word) => title.toLowerCase().includes(word.toLowerCase()))
            .map((word) => `${state}: the document title holds "${word}"`);

        return title === seen[0].title
            ? held
            : [
                  ...held,
                  `${state}: the document title is not the same in every state`,
              ];
    });
}
