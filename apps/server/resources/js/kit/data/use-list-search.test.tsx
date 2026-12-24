// The search word of a list (plan-WP-18 decision 21, trap 16) with the REAL Inertia client: router,
// page swap, history and Back. Only the server is played, by a fake HTTP client. A search word can
// name an illness: it may be in the header of a request and nowhere else.
import { createInertiaApp, router } from '@inertiajs/react';
import { waitFor } from '@testing-library/react';
import { createRoot } from 'react-dom/client';
import {
    afterEach,
    beforeAll,
    beforeEach,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import type { Paginated } from './list-query';
import { useCursorList, useListVisit } from './use-list';

// The setup file replaces the router by mocks; this file needs the real one.
vi.unmock('@inertiajs/react');

const WORD = 'রক্ত sugar';
const ALLOWED = { filters: ['kind'], sorts: [] };
const PAPERS = '/people/a/papers';

type Sent = { url: string; word?: string };
type Row = { id: string };

const sent: Sent[] = [];
/** Set by a test: the next answer is this failure instead of a page. */
let failure: 'offline' | 500 | null = null;
let said: string[] = [];
/** Whose session the server answers for; null = nobody is signed in. */
let viewer: string | null = 'a';

/** The rows the server finds: their ids say whether a word was asked, never the word itself. */
function answer(word: string | undefined, cursor: string | null) {
    const name = word === undefined ? 'all' : `found-${word.length}`;

    return {
        data: [{ id: `${name}-${cursor ?? 'first'}` }],
        meta: {
            limit: 20,
            has_more: cursor === null,
            next_cursor: cursor === null ? 'c2' : null,
        },
        links: { next: null },
    } satisfies Paginated<Row>;
}

function page(component: string, url: string, props: object = {}) {
    return {
        component,
        props: {
            errors: {},
            auth: { user: viewer === null ? null : { id: viewer } },
            ...props,
        },
        url,
        version: null,
        clearHistory: false,
        encryptHistory: false,
        flash: {},
    };
}

function List({ papers }: { papers: Paginated<Row> }) {
    const list = useListVisit('papers', ALLOWED, papers, { search: true });
    const more = useCursorList('papers', papers, ALLOWED, {
        search: list.shownWord,
    });

    return (
        <main>
            <output id="word">{list.word}</output>
            <output id="rows">
                {more.rows.map((row) => row.id).join(' ')}
            </output>
            <output id="failed">{list.failed ? 'failed' : 'fine'}</output>
            <button type="button" id="search" onClick={() => list.search(WORD)}>
                Search
            </button>
            <button type="button" id="empty" onClick={() => list.search('')}>
                Empty
            </button>
            <button
                type="button"
                id="clear"
                onClick={() => list.search('', { filters: { kind: null } })}
            >
                Clear
            </button>
            <button type="button" id="more" onClick={more.loadMore}>
                More
            </button>
            <button type="button" id="retry" onClick={list.retry}>
                Retry
            </button>
        </main>
    );
}

function Paper() {
    return <main id="paper" />;
}

const text = (id: string) => document.getElementById(id)?.textContent;
const press = (id: string) => document.getElementById(id)?.click();
const first = `found-${WORD.length}-first`;

/** Every place of the browser a word could stay in; it is in none of them, in no spelling. */
function expectNoTrace() {
    expect(window.history.state).not.toBeNull();
    const places = [
        window.location.href,
        JSON.stringify(window.history.state),
        JSON.stringify(Object.entries(window.localStorage)),
        JSON.stringify(Object.entries(window.sessionStorage)),
        document.cookie,
        document.title,
        ...sent.map(({ url }) => url),
        ...said,
    ].join('\n');

    for (const part of ['রক্ত', 'sugar', encodeURIComponent('রক্ত')]) {
        expect(places).not.toContain(part);
    }
}

beforeAll(async () => {
    // The app stands for the whole file, outside of act(): Inertia moves the pages by itself.
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', false);
    window.history.replaceState(null, '', PAPERS);
    const mount = document.createElement('div');
    document.body.append(mount);
    const request = (config: {
        url: string;
        headers?: Record<string, string>;
    }) => {
        const url = new URL(config.url, window.location.origin);
        const word = config.headers?.['X-Dorodi-Search'];
        sent.push({
            url: url.href,
            ...(word === undefined ? {} : { word }),
        });
        const failed = failure;
        failure = null;

        if (failed === 'offline') {
            return Promise.reject(new Error('offline'));
        }

        const body = url.pathname.endsWith('/papers')
            ? page('list', url.pathname + url.search, {
                  papers: answer(
                      word === undefined ? undefined : decodeURIComponent(word),
                      url.searchParams.get('cursor'),
                  ),
              })
            : page('paper', url.pathname);

        return Promise.resolve(
            failed === null
                ? {
                      status: 200,
                      data: JSON.stringify(body),
                      headers: { 'x-inertia': 'true' },
                  }
                : { status: failed, data: 'broken', headers: {} },
        );
    };
    await createInertiaApp({
        page: page('list', PAPERS, {
            papers: answer(undefined, null),
        }) as never,
        resolve: (name) => (name === 'list' ? List : Paper) as never,
        progress: false,
        http: { request } as never,
        setup: ({ App, props }) => {
            createRoot(mount).render(<App {...props} />);
        },
    });
    await waitFor(() => expect(text('rows')).toBe('all-first'));
});

async function openPaper() {
    router.visit('/paper');
    await waitFor(() =>
        expect(document.getElementById('paper')).not.toBeNull(),
    );
    sent.length = 0;
}

/** Another page, then the list through a link: a list that was just opened. */
async function openList() {
    await openPaper();
    router.visit(PAPERS);
    await waitFor(() => expect(text('rows')).toBe('all-first'));
    sent.length = 0;
}

beforeEach(async () => {
    said = [];

    for (const level of ['error', 'warn', 'log', 'info'] as const) {
        vi.spyOn(console, level).mockImplementation((...parts: unknown[]) => {
            said.push(parts.map(String).join(' '));
        });
    }

    await openList();
});

afterEach(() => {
    failure = null;
    viewer = 'a';
});

it('a search and its next page leave no trace outside the header', async () => {
    press('search');
    await waitFor(() => expect(text('rows')).toBe(first));
    expect(text('word')).toBe(WORD);
    press('more');
    await waitFor(() =>
        expect(text('rows')).toBe(`${first} found-${WORD.length}-c2`),
    );

    expect(sent.map(({ word }) => word)).toEqual([
        encodeURIComponent(WORD),
        encodeURIComponent(WORD),
    ]);
    expectNoTrace();
});

it('one press clears the word and the filters with one request', async () => {
    router.visit(`${PAPERS}?filter[kind]=image`);
    await waitFor(() => expect(window.location.search).not.toBe(''));
    press('search');
    await waitFor(() => expect(text('rows')).toBe(first));
    expect(new URL(sent.at(-1)!.url).search).not.toBe('');
    sent.length = 0;

    press('clear');
    await waitFor(() => expect(text('rows')).toBe('all-first'));
    expect(sent).toEqual([{ url: `${window.location.origin}${PAPERS}` }]);
    expect(text('word')).toBe('');
});

it('Back sends the word again and shows it in the box', async () => {
    press('search');
    await waitFor(() => expect(text('rows')).toBe(first));
    await openPaper();
    expectNoTrace();

    window.history.back();
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0]?.word).toBe(encodeURIComponent(WORD));
    await waitFor(() => expect(text('word')).toBe(WORD));
    await waitFor(() => expect(text('rows')).toBe(first));
    expect(window.location.pathname).toBe(PAPERS);

    press('more');
    await waitFor(() => expect(sent).toHaveLength(2));
    expect(sent[1]?.word).toBe(encodeURIComponent(WORD));
    expectNoTrace();
});

it('Back to a list whose field was emptied sends no header', async () => {
    press('search');
    await waitFor(() => expect(text('rows')).toBe(first));
    press('empty');
    await waitFor(() => expect(text('rows')).toBe('all-first'));
    await openPaper();

    window.history.back();
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0]).not.toHaveProperty('word');
    await waitFor(() => expect(text('rows')).toBe('all-first'));
    expect(text('word')).toBe('');
});

it('a list opened by a link starts empty and forgets the word for good', async () => {
    press('search');
    await waitFor(() => expect(text('rows')).toBe(first));
    await openList();
    expect(text('word')).toBe('');
    await openPaper();

    window.history.back();
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0]).not.toHaveProperty('word');
    expect(text('word')).toBe('');
});

it.each(['offline', 500] as const)(
    'a search that fails (%s) says nothing of the word, and retry sends it again',
    async (kind) => {
        failure = kind;
        press('search');
        await waitFor(() => expect(text('failed')).toBe('failed'));
        expectNoTrace();

        press('retry');
        await waitFor(() => expect(text('rows')).toBe(first));
        expect(sent.map(({ word }) => word)).toEqual([
            encodeURIComponent(WORD),
            encodeURIComponent(WORD),
        ]);
        expectNoTrace();
    },
);

// One phone, two adults who may both open this list, and no page load in between. The history of
// the first one is still readable here (no encryption in this file), so only the memory is tested.
it.each([
    ['signs out and the other one signs in', [null, 'b']],
    ['makes way for the other one at once', ['b']],
    ['signs out and comes back', [null, 'a']],
] as const)(
    'somebody searches, %s: Back shows no word and sends none',
    async (_, sessions) => {
        press('search');
        await waitFor(() => expect(text('rows')).toBe(first));

        for (const [step, session] of sessions.entries()) {
            viewer = session;
            router.visit(`/session/${step}`);
            await waitFor(() =>
                expect(window.location.pathname).toBe(`/session/${step}`),
            );
        }

        await waitFor(() =>
            expect(document.getElementById('paper')).not.toBeNull(),
        );
        sent.length = 0;
        window.history.go(-sessions.length);
        await waitFor(() => expect(sent).toHaveLength(1));
        expect(sent[0]).not.toHaveProperty('word');
        await waitFor(() => expect(text('rows')).toBe('all-first'));
        expect(text('word')).toBe('');
    },
);
