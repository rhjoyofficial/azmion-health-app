// The login ends while a paper is on its way (walk of 26 Dec, M1). With the REAL client of Inertia and a real 302: the pictures
// are only in the memory of this page, so it must stay open, also when it is the save that meets the end of the login.
import { createInertiaApp } from '@inertiajs/react';
import { configure, screen, within } from '@testing-library/react';
import { afterAll, beforeAll, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { TooltipProvider } from '@/components/ui/tooltip';
import { LOGIN_IS_OVER } from '@/kit/test/browser-server';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import type { Asked } from '@/kit/test/played-server';
import { siteProps } from '@/kit/test/site-props';
import { uploadOpened, vaultPageStates } from '@/kit/test/vault-pages';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import VaultAdd from './add';
import VaultItem from './item';

vi.unmock('@inertiajs/react');

const pages: Record<string, unknown> = {
    'patient/vault/add': VaultAdd,
    'patient/vault/item': VaultItem,
};
const add = vaultPageStates['patient/vault/add'].full.props;
const ADD = '/app/people/p1/vault/add';
const startUrl = window.location.href;
const realFetch = window.fetch;

let isSignedIn = true;
/** The pages that arrived, and the upload calls in order. */
let calls: string[] = [];
let saves: Asked[] = [];

const shared = {
    ...siteProps('en'),
    auth: { user: { id: 'u1', name: 'Rahima Begum' }, permissions: [] },
    pickedPerson: null,
    sidebar: 'expanded',
    sampleMode: false,
    sessionTimeout: null,
    errors: {},
};
const pageOf = (component: string, url: string, props: object) =>
    ({
        component,
        url,
        props: { ...shared, ...props },
        version: null,
        flash: {},
    }) as never;

/** The upload calls go by fetch(). Without a login the real server of this test answers, with a real 302. */
const uploads = (async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = typeof input === 'string' ? input : '';

    if (!url.startsWith('/app/people/')) {
        return realFetch(input, init);
    }

    if (!isSignedIn) {
        return realFetch(LOGIN_IS_OVER);
    }

    const body = init?.body;
    const page = body instanceof FormData ? body.get('page_no') : null;
    calls.push(page ? `page ${page as string}` : 'open');

    if (calls.length === 2) {
        // Somebody signs out in another tab after the first page.
        isSignedIn = false;
    }

    return Response.json(page ? { page: Number(page) } : uploadOpened, {
        status: 201,
    });
}) as typeof fetch;

async function photo(name: string): Promise<File> {
    const canvas = document.createElement('canvas');
    canvas.width = 1000;
    canvas.height = 1400;
    canvas.getContext('2d')!.fillRect(100, 100, 400, 200);
    const blob = await new Promise<Blob | null>((done) => {
        canvas.toBlob(done, 'image/jpeg');
    });

    return new File([blob!], name, { type: 'image/jpeg' });
}

const confirm = async () =>
    userEvent.click(
        await screen.findByRole('button', {
            name: w('en', 'vault_pages.add.confirm'),
        }),
    );

async function expectSignedOutHere() {
    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent(w('en', 'auth.signed_out'));
    expect(
        within(alert).getByRole('link', {
            name: new RegExp(w('en', 'auth.sign_in_again')),
        }),
    ).toHaveAttribute('target', '_blank');
    expect(window.location.pathname).toBe(ADD);
    expect(screen.getByRole('img')).toBeVisible();
    expect(screen.getByLabelText(/Name of the paper/)).toHaveValue(
        'Vaccine card',
    );
}

// The page makes the photo smaller before it shows its fields: more than a second on a busy PC.
configure({ asyncUtilTimeout: 20_000 });

beforeAll(async () => {
    await browser.viewport(360, 780);
    await preloadMessages('en', 'patient');
    window.history.replaceState(null, '', ADD);
    window.fetch = uploads;
    saves = playServer(() =>
        isSignedIn
            ? {
                  page: pageOf(
                      'patient/vault/item',
                      '/app/people/p1/vault/items/new',
                      {
                          ...vaultPageStates['patient/vault/item'].looksTheSame
                              .props,
                          title: 'Vaccine card',
                          pages: [],
                      },
                  ),
              }
            : { page: pageOf('patient/auth/sign-in', '/app/sign-in', {}) },
    );
    const mount = document.createElement('div');
    mount.id = 'app';
    document.body.append(mount);
    await createInertiaApp({
        page: pageOf('patient/vault/add', ADD, add),
        resolve: (name) => pages[name] as never,
        layout: () => KitRoot,
        progress: false,
        withApp: (app) => (
            <TooltipProvider delayDuration={0}>{app}</TooltipProvider>
        ),
    });
});

afterAll(() => {
    vi.unstubAllGlobals();
    window.fetch = realFetch;
    window.history.replaceState(null, '', startUrl);
});

it('keeps the page and its pictures at a page and at the save, and makes one whole paper after the new sign-in', async () => {
    const files = new DataTransfer();
    files.items.add(await photo('IMG_1.jpg'));
    files.items.add(await photo('IMG_2.jpg'));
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

    await confirm();
    await expectSignedOutHere();
    expect(calls).toEqual(['open', 'page 1']);

    // Signed in again in the other tab, and out once more just before the save.
    isSignedIn = true;
    const arrives = window.fetch;
    window.fetch = (async (...asked: Parameters<typeof fetch>) => {
        const answer = await arrives(...asked);
        isSignedIn = false;

        return answer;
    }) as typeof fetch;
    await confirm();
    await expect.poll(() => saves.length).toBe(1);
    await expectSignedOutHere();
    expect(calls).toEqual(['open', 'page 1', 'page 2']);

    isSignedIn = true;
    screen.getByLabelText(/Date on the paper/).scrollIntoView();
    expect(window.scrollY).toBeGreaterThan(300);
    await confirm();
    await screen.findByRole('heading', { level: 1, name: /Vaccine card/ });
    expect(calls).toEqual(['open', 'page 1', 'page 2']);
    expect(saves).toHaveLength(2);

    // M2: at its top, with the word on it and the hint about the other paper in sight.
    const word = screen.getByRole('group', {
        name: w('en', 'vault_pages.item.added'),
    });
    expect(word).toHaveFocus();
    expect(window.scrollY).toBe(0);

    for (const news of [word, screen.getByText(/This looks the same as/)]) {
        const { top, bottom } = news.getBoundingClientRect();
        expect(top).toBeGreaterThan(0);
        expect(bottom).toBeLessThan(window.innerHeight);
    }
});
