// A share that ends or is stopped while a page of the doctor is open (plan-WP-18 decisions 14 and
// 42), with the REAL Inertia client in Chromium. Only the server is played, by a fake HTTP client
// that answers what the server answers: 404 as the app's error page for a visit, a plain 404 for a
// partial reload (App\Http\Errors\ErrorPages).
import { createInertiaApp, router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import {
    afterAll,
    beforeAll,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { TooltipProvider } from '@/components/ui/tooltip';
import { w } from '@/kit/test/lang-words';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import ErrorScreen from '@/pages/error';
import {
    doctor,
    listOf,
    paper,
    people,
    person,
    shared,
} from './browser-fixtures';
import SharedRecordsIndex from './index';
import SharedItem from './item';
import SharedPerson from './person';

// The real client in this file (browser-setup.ts mocks it for every other page test).
vi.unmock('@inertiajs/react');

type Asked = { path: string; only: string | null; poll: boolean };
type Reply = { status: number; component?: string; props?: object };

const pages: Record<string, unknown> = {
    'console/shared-records/index': SharedRecordsIndex,
    'console/shared-records/person': SharedPerson,
    'console/shared-records/item': SharedItem,
    error: ErrorScreen,
};
const startUrl = window.location.href;
const personUrl = `${shared}/p2`;
const paperUrl = `${personUrl}/items/i1`;
const title = person.items.data[0].title;

let asked: Asked[] = [];
/** What the played server does now; the first match wins, anything else is a 404. */
let server: (question: Asked) => Reply | undefined = () => undefined;

const common = () => ({
    ...doctor(),
    brand: {
        name_en: 'Dorodi',
        name_bn: 'দরদী',
        name: 'Dorodi',
        logo_url: '/brand/dorodi-mark-full-colour.svg',
        css_vars: {},
        version: 'design',
    },
    prefs: {
        locale: 'en',
        locales: ['bn', 'en'],
        digits: 'latin',
        number_grouping: 'lakh',
        large_text: false,
        low_data: false,
        theme: 'light',
    },
});

const pageOf = (component: string, url: string, props: object) => ({
    component,
    props: { ...common(), ...props },
    url,
    version: null,
    clearHistory: false,
    encryptHistory: false,
    flash: {},
});

async function request(config: {
    url: string;
    headers?: Record<string, unknown>;
}) {
    const url = new URL(config.url, window.location.origin);
    const headers = Object.fromEntries(
        Object.entries(config.headers ?? {}).map(([name, value]) => [
            name.toLowerCase(),
            String(value),
        ]),
    );
    const question: Asked = {
        path: `${url.pathname}${url.search}`,
        only: headers['x-inertia-partial-data'] ?? null,
        poll: 'x-dorodi-poll' in headers,
    };
    asked.push(question);
    const reply = server(question) ?? { status: 404 };

    if (reply.status !== 200 && question.only !== null) {
        return { status: reply.status, data: 'no', headers: {} };
    }

    return {
        status: reply.status,
        data: JSON.stringify(
            reply.status === 200
                ? pageOf(reply.component!, question.path, reply.props!)
                : pageOf('error', question.path, { status: reply.status }),
        ),
        headers: { 'x-inertia': 'true' },
    };
}

/** The app is started once, as in a browser: Inertia starts its router once for each document. */
async function startApp() {
    const mount = document.createElement('div');
    mount.id = 'app';
    document.body.append(mount);
    await createInertiaApp({
        page: pageOf('error', '/console', { status: 404 }) as never,
        resolve: (name) => pages[name] as never,
        layout: () => KitRoot,
        progress: false,
        http: { request } as never,
        strictMode: true,
        withApp: (app) => (
            <TooltipProvider delayDuration={0}>{app}</TooltipProvider>
        ),
    });
}

/** The doctor comes to a page; from here the server of the test answers. */
async function openAt(component: string, url: string, props: object) {
    const later = server;
    // Only the page itself: what it asks as soon as it is there belongs to the test.
    server = () => {
        server = later;
        asked = [];

        return { status: 200, component, props };
    };
    await new Promise<void>((done) => {
        router.visit(url, { onFinish: () => done() });
    });
}

const openPerson = (props: object = person) =>
    openAt('console/shared-records/person', personUrl, props);

const openPaper = (props: object = paper) =>
    openAt('console/shared-records/item', paperUrl, props);

beforeAll(async () => {
    await preloadMessages('en');
    await startApp();
});

beforeEach(async () => {
    asked = [];
    server = () => undefined;
    await browser.viewport(1440, 900);
});

afterAll(() => {
    window.history.replaceState(null, '', startUrl);
});

describe('a share that ends while a page is open', () => {
    it('takes a paper out of the list when it cannot be opened any more', async () => {
        server = ({ only }) =>
            only === 'items'
                ? {
                      status: 200,
                      component: 'console/shared-records/person',
                      props: { items: listOf(person.items.data.slice(1)) },
                  }
                : undefined;
        await openPerson();
        await userEvent.click(await screen.findByRole('link', { name: title }));

        const lost = w('en', 'console_vault.papers.lost');
        const words = await screen.findByText(lost);
        expect(words).toBeVisible();
        // Nothing stands after it: the server did not say why.
        const note = words.closest('[role="status"]')!;
        expect(note.textContent.endsWith(lost)).toBe(true);
        await expect.poll(() => screen.queryByText(title)).toBeNull();
        expect(screen.getByText('HbA1c')).toBeVisible();
        expect(asked).toEqual([
            { path: paperUrl, only: null, poll: false },
            { path: personUrl, only: 'items', poll: true },
        ]);
        expect(window.location.pathname).toBe(personUrl);
    });

    it('takes every paper away when the whole share is over', async () => {
        await openPerson();
        await userEvent.click(await screen.findByRole('link', { name: title }));

        expect(
            await screen.findByText(w('en', 'console_vault.ended.title')),
        ).toBeVisible();
        const main = document.querySelector('main')!;
        expect(main.textContent).not.toContain('HbA1c');
        expect(document.body.textContent).not.toContain(person.personName);
        expect(
            screen.getByRole('link', {
                name: w('en', 'console_vault.papers.back'),
            }),
        ).toHaveAttribute('href', shared);
    });

    it('says why "Load more" got nothing, instead of blaming the connection', async () => {
        await openPerson();
        await userEvent.click(
            await screen.findByRole('button', { name: 'Load more' }),
        );

        expect(
            await screen.findByText(w('en', 'console_vault.ended.title')),
        ).toBeVisible();
        expect(screen.queryByText(title)).toBeNull();
    });

    it('keeps the rows when "Load more" failed for another reason', async () => {
        server = ({ only }) =>
            only === 'personName'
                ? {
                      status: 200,
                      component: 'console/shared-records/person',
                      props: { personName: person.personName },
                  }
                : { status: 500 };
        await openPerson();
        await userEvent.click(
            await screen.findByRole('button', { name: 'Load more' }),
        );
        await expect.poll(() => asked.length).toBe(2);

        expect(
            await screen.findByText(
                w('en', 'data.pagination.load_more_failed'),
            ),
        ).toBeVisible();
        expect(screen.getByText(title)).toBeVisible();
    });

    it('looks again when the doctor goes back to the list', async () => {
        server = ({ path, only }) =>
            path === paperUrl && only === null
                ? {
                      status: 200,
                      component: 'console/shared-records/item',
                      props: paper,
                  }
                : undefined;
        await openPerson();
        await userEvent.click(await screen.findByRole('link', { name: title }));
        await screen.findByRole('heading', { level: 1, name: title });
        window.history.back();

        expect(
            await screen.findByText(w('en', 'console_vault.ended.title')),
        ).toBeVisible();
        expect(asked.at(-1)).toEqual({
            path: personUrl,
            only: 'items',
            poll: true,
        });
    });

    it('looks again when the doctor goes back to an open paper', async () => {
        server = ({ path, only }) =>
            path === personUrl && only === null
                ? {
                      status: 200,
                      component: 'console/shared-records/person',
                      props: person,
                  }
                : undefined;
        await openPaper();
        await userEvent.click(
            await screen.findByRole('link', {
                name: w('en', 'console_vault.paper.back'),
            }),
        );
        await screen.findByText('HbA1c');
        window.history.back();

        expect(
            await screen.findByText(w('en', 'console_vault.ended.title')),
        ).toBeVisible();
        expect(document.body.textContent).not.toContain(person.personName);
        expect(asked.at(-1)).toEqual({
            path: paperUrl,
            only: 'pages',
            poll: true,
        });
    });

    it('looks again when the doctor comes back to the tab after a while', async () => {
        const hidden = vi.spyOn(document, 'hidden', 'get');
        const now = vi.spyOn(Date, 'now');
        const start = performance.timeOrigin + performance.now();
        await openPerson();
        await screen.findByText(title);

        now.mockReturnValue(start);
        hidden.mockReturnValue(true);
        document.dispatchEvent(new Event('visibilitychange'));
        now.mockReturnValue(start + 5_000);
        hidden.mockReturnValue(false);
        document.dispatchEvent(new Event('visibilitychange'));
        expect(asked).toEqual([]);

        hidden.mockReturnValue(true);
        document.dispatchEvent(new Event('visibilitychange'));
        now.mockReturnValue(start + 10 * 60_000);
        hidden.mockReturnValue(false);
        document.dispatchEvent(new Event('visibilitychange'));

        expect(
            await screen.findByText(w('en', 'console_vault.ended.title')),
        ).toBeVisible();
    });

    it('takes the patient out of the list when nothing of them can be opened', async () => {
        server = ({ only }) =>
            only === 'people'
                ? {
                      status: 200,
                      component: 'console/shared-records/index',
                      props: {
                          people: listOf(people.people.data.slice(1)),
                          mayRead: true,
                          withdrawn: [],
                      },
                  }
                : undefined;
        await openAt('console/shared-records/index', shared, people);
        await userEvent.click(
            await screen.findByRole('link', { name: 'Kamal Hossain' }),
        );

        expect(
            await screen.findByText(w('en', 'console_vault.people.lost')),
        ).toBeVisible();
        await expect.poll(() => screen.queryByText('Kamal Hossain')).toBeNull();
        expect(screen.getByText('Farid Ahmed')).toBeVisible();
    });

    it('takes every patient off the list when the doctor may not read any more', async () => {
        // The page asks for the rows alone; the server sends the reason with them (Inertia::always).
        server = ({ only }) =>
            only === 'people'
                ? {
                      status: 200,
                      component: 'console/shared-records/index',
                      props: {
                          people: listOf([]),
                          mayRead: false,
                          withdrawn: [],
                      },
                  }
                : undefined;
        await openAt('console/shared-records/index', shared, people);
        await userEvent.click(
            await screen.findByRole('button', { name: 'Load more' }),
        );

        expect(
            await screen.findByText(w('en', 'console_vault.people.closed')),
        ).toBeVisible();
        expect(document.body.textContent).not.toContain('Kamal Hossain');
        expect(
            screen.queryByText(w('en', 'console_vault.people.empty')),
        ).toBeNull();
    });

    it('takes the pictures away and leads to the list', async () => {
        // The link of the first picture is refused by the server: the page asks at once.
        await openPaper({
            ...paper,
            pages: [
                { ...paper.pages[0], url: 'data:image/png;base64,AAAA' },
                ...paper.pages.slice(1),
            ],
        });

        expect(
            await screen.findByText(w('en', 'console_vault.ended.title')),
        ).toBeVisible();
        expect(document.querySelector('main img')).toBeNull();
        expect(document.body.textContent).not.toContain(title);
        expect(asked).toEqual([{ path: paperUrl, only: 'pages', poll: true }]);

        expect(
            screen.getByRole('link', {
                name: w('en', 'console_vault.papers.back'),
            }),
        ).toHaveAttribute('href', shared);
    });

    it('says the same when the way back to the patient is closed too', async () => {
        await openPaper();
        await userEvent.click(
            await screen.findByRole('link', {
                name: w('en', 'console_vault.paper.back'),
            }),
        );

        expect(
            await screen.findByText(w('en', 'console_vault.ended.title')),
        ).toBeVisible();
        expect(document.body.textContent).not.toContain(title);
        expect(
            screen.getByRole('link', {
                name: w('en', 'console_vault.papers.back'),
            }),
        ).toHaveAttribute('href', shared);
    });
});
