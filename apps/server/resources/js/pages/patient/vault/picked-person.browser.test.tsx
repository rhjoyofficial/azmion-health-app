// A parent picks the child on the home page, opens the health records from the menu and adds a paper
// (plan-WP-18, "a parent picks a child in the person picker and sees the child's vault"). With the REAL
// Inertia client in Chromium; only the server is played, and it keeps the papers of each person apart, so a
// paper that goes to the wrong person is seen here. VaultMenuTest asks the real server who may read.
import { createInertiaApp, router } from '@inertiajs/react';
import { configure, screen } from '@testing-library/react';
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
import { uploadOpened, vaultPageStates } from '@/kit/test/vault-pages';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import ErrorScreen from '@/pages/error';
import type { VaultItemRow } from '@/types/vault-pages';
import PatientHome from '../home';
import { emptyHome } from '../home-fixtures';
import VaultAdd from './add';
import VaultIndex from './index';
import VaultItem from './item';

// The real client in this file (browser-setup.ts mocks it for every other page test).
vi.unmock('@inertiajs/react');

const pages: Record<string, unknown> = {
    'patient/home': PatientHome,
    'patient/vault/index': VaultIndex,
    'patient/vault/add': VaultAdd,
    'patient/vault/item': VaultItem,
    error: ErrorScreen,
};
const names: Record<string, string> = { p1: 'Rahima Begum', p2: 'Tuni' };
const startUrl = window.location.href;
const realFetch = window.fetch;

/** What the played server holds. */
let picked: string | null = null;
let mayRead = true;
let papers: Record<string, VaultItemRow[]> = {};
let calls: string[] = [];

const listOf = (data: VaultItemRow[]) => ({
    ...vaultPageStates['patient/vault/index'].empty.props.items,
    data,
});

const shared = () => ({
    auth: {
        user: { id: 'u1', name: names.p1 },
        permissions: ['vault.records.read', 'vault.records.upload'],
    },
    pickedPerson: picked && {
        personId: picked,
        name: names[picked],
        backUrl: '/app/people/p1/pick',
        mayReadVault: mayRead,
    },
    sidebar: 'expanded',
    sampleMode: false,
    sessionTimeout: null,
    errors: {},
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

const home = () => ({
    ...emptyHome,
    // The way to the records that this test opens is the one of the menu.
    ways: { isRead: true, data: null },
    picker: {
        people: Object.entries(names).map(([id, name]) => ({
            personId: id,
            name,
            kind: id === 'p1' ? 'self' : 'dependant',
            relationship: id === 'p1' ? null : 'daughter',
            consentNeeded: false,
            consentUrl: null,
            pickUrl: `/app/people/${id}/pick`,
        })),
        currentId: picked ?? 'p1',
        addUrl: null,
    },
});

/** One answer of the played server: the page and the address it ends on. */
function answer(
    method: string,
    path: string,
    body: Record<string, string>,
): { component: string; props: object; url?: string } | null {
    const [, id = 'p1', rest = ''] =
        /^\/app\/people\/(p\d)(\/.*)$/.exec(path) ?? [];
    const personName = names[id];
    // As the server: the person of the page, and nobody on the own records.
    const barName = id === 'p1' ? null : personName;
    const vault = `/app/people/${id}/vault`;

    if (path === '/app') {
        return { component: 'patient/home', props: home() };
    }

    if (method === 'post' && rest === '/pick') {
        picked = id === 'p1' ? null : id;

        return { component: 'patient/home', props: home(), url: '/app' };
    }

    if (id !== 'p1' && !mayRead) {
        return null;
    }

    if (method === 'get' && (path === '/app/vault' || rest === '/vault')) {
        return {
            component: 'patient/vault/index',
            props: {
                ...vaultPageStates['patient/vault/index'].empty.props,
                personName,
                barName,
                items: listOf(papers[id] ?? []),
                addUrl: `${vault}/add`,
            },
        };
    }

    if (rest === '/vault/add') {
        return {
            component: 'patient/vault/add',
            props: {
                ...vaultPageStates['patient/vault/add'].full.props,
                personName,
                barName,
                openUrl: `${vault}/uploads`,
                saveUrl: `${vault}/items`,
                backUrl: vault,
            },
        };
    }

    if (method === 'post' && rest === '/vault/items') {
        papers[id] = [
            ...(papers[id] ?? []),
            {
                ...vaultPageStates['patient/vault/index'].full.props.items
                    .data[0],
                title: body.title,
                url: `${vault}/items/new`,
            },
        ];

        return {
            component: 'patient/vault/item',
            props: {
                ...vaultPageStates['patient/vault/item'].full.props,
                personName,
                barName,
                title: body.title,
                pages: [],
                backUrl: vault,
            },
            url: `${vault}/items/new`,
        };
    }

    return null;
}

async function request(config: {
    method?: string;
    url: string;
    data?: unknown;
}) {
    const url = new URL(config.url, window.location.origin);
    const method = (config.method ?? 'get').toLowerCase();
    calls.push(`${method} ${url.pathname}`);
    const body = (
        typeof config.data === 'string'
            ? JSON.parse(config.data)
            : config.data instanceof FormData
              ? Object.fromEntries(config.data)
              : (config.data ?? {})
    ) as Record<string, string>;
    const found = answer(method, url.pathname, body);
    const { component, props } = found ?? {
        component: 'error',
        props: { status: 404 },
    };

    return {
        status: found ? 200 : 404,
        data: JSON.stringify({
            component,
            props: { ...shared(), ...props },
            url: found?.url ?? `${url.pathname}${url.search}`,
            version: null,
            clearHistory: false,
            encryptHistory: false,
            flash: {},
        }),
        headers: { 'x-inertia': 'true' },
    };
}

/** The app is started once, as in a browser: Inertia starts its router once for each document. */
async function startApp() {
    const mount = document.createElement('div');
    mount.id = 'app';
    document.body.append(mount);
    await createInertiaApp({
        page: {
            component: 'patient/home',
            props: { ...shared(), ...home() },
            url: '/app',
            version: null,
        } as never,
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

/** The uploads go by fetch, not through Inertia. */
const uploads = (async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = typeof input === 'string' ? input : '';

    if (!url.startsWith('/app/people/')) {
        return realFetch(input, init);
    }

    calls.push(`${(init?.method ?? 'GET').toLowerCase()} ${url}`);
    const place = url.replace(/\/uploads.*$/, '/uploads');

    return Response.json(
        url.endsWith('/uploads')
            ? {
                  ...uploadOpened,
                  pagesUrl: `${place}/up1/pages`,
                  originalUrl: null,
                  abandonUrl: `${place}/up1`,
              }
            : { page: 1 },
        { status: 201 },
    );
}) as typeof fetch;

const comeHome = () =>
    new Promise<void>((done) => {
        router.visit('/app', { onFinish: () => done() });
    });
const entry = () =>
    screen.findByRole('link', { name: w('en', 'vault_pages.title') });

async function pickTuni() {
    await userEvent.click(
        await screen.findByRole('button', { name: /Rahima Begum/ }),
    );
    await userEvent.click(
        await screen.findByRole('menuitemradio', { name: /Tuni/ }),
    );
    await expect
        .poll(() => document.querySelector('[data-acting-for]')?.textContent)
        .toContain('Tuni');
}

async function photo(): Promise<File> {
    const canvas = document.createElement('canvas');
    canvas.width = 1000;
    canvas.height = 1400;
    canvas.getContext('2d')!.fillRect(100, 100, 400, 200);
    const blob = await new Promise<Blob | null>((done) => {
        canvas.toBlob(done, 'image/jpeg');
    });

    return new File([blob!], 'IMG_1.jpg', { type: 'image/jpeg' });
}

// The page makes the photo smaller before it shows its fields: more than a second on a busy PC.
configure({ asyncUtilTimeout: 20_000 });

beforeAll(async () => {
    await preloadMessages('en', 'patient');
    await preloadMessages('en', 'patient_home');
    await startApp();
});

beforeEach(async () => {
    picked = null;
    mayRead = true;
    papers = {};
    window.fetch = uploads;
    await browser.viewport(1440, 900);
    await comeHome();
    calls = [];
});

afterAll(() => {
    window.fetch = realFetch;
    window.history.replaceState(null, '', startUrl);
});

describe('the health records of the picked child', () => {
    it('are what the menu opens, and a new paper stands there and nowhere else', async () => {
        await pickTuni();
        await userEvent.click(await entry());
        expect(
            await screen.findByRole('heading', { level: 1, name: /Tuni/ }),
        ).toBeVisible();
        expect(window.location.pathname).toBe('/app/people/p2/vault');

        const add = await screen.findAllByRole('link', {
            name: w('en', 'vault_pages.list.add'),
        });
        await userEvent.click(add[0]);
        await screen.findByRole('heading', {
            level: 1,
            name: w('en', 'vault_pages.add.title'),
        });
        expect(document.querySelector('main')).toHaveTextContent('Tuni');
        expect(document.querySelector('[data-acting-for]')).toHaveTextContent(
            'Tuni',
        );

        const files = new DataTransfer();
        files.items.add(await photo());
        const input =
            document.querySelector<HTMLInputElement>('input[type="file"]')!;
        input.files = files.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));

        await userEvent.type(
            await screen.findByLabelText(/Name of the paper/),
            'Vaccine card',
        );
        await userEvent.selectOptions(
            screen.getByLabelText(/Kind of paper/),
            'Report',
        );
        await userEvent.type(
            screen.getByLabelText(/Date on the paper/),
            '01/12/2026',
        );
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'vault_pages.add.confirm'),
            }),
        );
        await screen.findByRole('heading', { level: 1, name: /Vaccine card/ });
        await userEvent.click(await entry());

        expect(
            await screen.findByRole('link', { name: /Vaccine card/ }),
        ).toBeVisible();
        expect(papers.p2).toHaveLength(1);
        expect(papers.p1).toBeUndefined();
        expect(calls.filter((call) => call.includes('/people/p1/'))).toEqual(
            [],
        );
    });

    it('end in "not found" when the right ended meanwhile, never in the papers of the parent', async () => {
        await pickTuni();
        mayRead = false;
        await userEvent.click(await entry());

        expect(
            await screen.findByText(w('en', 'feedback.error_page.404.title')),
        ).toBeVisible();
        expect(calls.at(-1)).toBe('get /app/people/p2/vault');
        expect(calls).not.toContain('get /app/vault');
    });
});
