// The login is over and the answer to a press is the sign-in page (second walk of 26 Dec, N2): it opened as far down as the page
// before it, on a phone only its footer was seen. With the REAL client of Inertia, because it is the client that moves the page.
import { createInertiaApp, router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import { afterAll, beforeAll, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { TooltipProvider } from '@/components/ui/tooltip';
import { pressByHand } from '@/kit/test/browser-hand';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import type { PlayedAnswer } from '@/kit/test/played-server';
import { siteProps } from '@/kit/test/site-props';
import { vaultPageStates } from '@/kit/test/vault-pages';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import SharedItem from '@/pages/console/shared-records/item';
import VaultItem from './item';
import VaultShares from './shares';
import VaultShareNew from './share-new';

vi.unmock('@inertiajs/react');

const SIGN_IN = 'Sign in to Dorodi';
const pages: Record<string, unknown> = {
    'patient/vault/item': VaultItem,
    'patient/vault/share-new': VaultShareNew,
    'patient/vault/shares': VaultShares,
    'console/shared-records/item': SharedItem,
    // As tall as the real one with its footer.
    'patient/auth/sign-in': () => (
        <main style={{ minHeight: 3000 }}>
            <h1>{SIGN_IN}</h1>
        </main>
    ),
    start: () => <main>Start</main>,
};
const startUrl = window.location.href;
const shared = {
    ...siteProps('en'),
    auth: { user: { id: 'u1', name: 'Rahima Begum' }, permissions: [] },
    pickedPerson: null,
    sidebar: 'expanded',
    sampleMode: false,
    sessionTimeout: null,
    errors: {},
};
const pageOf = (component: string, url: string, props: object = {}) =>
    ({
        component,
        url,
        props: { ...shared, ...props },
        version: null,
        flash: {},
    }) as never;
let next: PlayedAnswer = {};

/** Each case presses where the window of the case before it has just stood. */
const press = (element: HTMLElement) =>
    pressByHand(browser.elementLocator(element));

const button = (key: string) =>
    screen.getByRole('button', { name: w('en', key) });
const inDialog = async (role: 'alertdialog' | 'dialog', key: string) =>
    press(
        within(await screen.findByRole(role)).getByRole('button', {
            name: w('en', key),
        }),
    );

async function open(component: string, url: string, props: object) {
    next = { page: pageOf(component, url, props) };
    router.visit(url);
    await expect.poll(() => window.location.pathname).toBe(url);
    // The page is longer than the window whatever its pictures do: a press happens far down.
    document.getElementById('app')!.style.paddingTop = '900px';
    window.scrollTo(0, document.documentElement.scrollHeight);
    expect(window.scrollY).toBeGreaterThan(300);
}

/** The login ends now: every later answer is the sign-in page. Before that a reload of the page itself gets its own page. */
function loginEnds() {
    next = { page: pageOf('patient/auth/sign-in', '/app/sign-in') };
}

async function expectSignInAtItsTop(withFocus: boolean) {
    const heading = await screen.findByRole('heading', { name: SIGN_IN });
    await expect.poll(() => window.scrollY).toBe(0);

    if (withFocus) {
        await expect.poll(() => document.activeElement).toBe(heading);
    }
}

/** Opens without a server. */
const PICTURE =
    'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
const { props: fullItem } = vaultPageStates['patient/vault/item'].full;
/**
 * With pictures that open. One that does not makes the page ask for fresh links by itself (parts/viewer.tsx, didNotOpen), and when the
 * login has ended by then, the sign-in page comes before anybody has pressed.
 */
const item = {
    ...fullItem,
    pages: fullItem.pages.map((page) => ({ ...page, url: PICTURE })),
};
const share = vaultPageStates['patient/vault/share-new'].full.props;
const shares = vaultPageStates['patient/vault/shares'].full.props;
const openItem = () =>
    open('patient/vault/item', '/app/people/p1/vault/items/i1', item);

beforeAll(async () => {
    await preloadMessages('en', 'patient');
    await preloadMessages('en', 'console');
    window.history.replaceState(null, '', '/start');
    playServer(() => next);
    const mount = document.createElement('div');
    mount.id = 'app';
    document.body.append(mount);
    await createInertiaApp({
        page: pageOf('start', '/start'),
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
    window.history.replaceState(null, '', startUrl);
});

/** The form with a paper, a doctor and an end, and the question open. */
async function askToShare() {
    await open(
        'patient/vault/share-new',
        '/app/people/p1/vault/shares/new',
        share,
    );
    window.fetch = (async () =>
        Response.json({
            data: [
                {
                    id: 'd1',
                    name: 'Dr. Salma Karim',
                    bmdcNumber: 'A-12345',
                    specialities: [],
                },
            ],
        })) as typeof fetch;
    await userEvent.type(screen.getByRole('searchbox'), 'Salma');
    await press(await screen.findByRole('button', { name: /Salma/ }));
    await press(screen.getAllByRole('radio')[0]);
    await press(button('vault_pages.share.next'));
    await screen.findByRole('alertdialog');
}

/** What was pressed, and whether the focus goes to the new heading: a page that only asks for its own props keeps to the place. */
const presses: [string, () => Promise<unknown>, boolean?][] = [
    [
        'hide',
        async () => {
            await openItem();
            await press(button('vault_pages.action.hide'));
            loginEnds();
            await inDialog('alertdialog', 'vault_pages.hide.confirm');
        },
    ],
    [
        'save a change',
        async () => {
            await openItem();
            await press(button('vault_pages.action.edit'));
            loginEnds();
            await inDialog('dialog', 'vault_pages.edit.save');
        },
    ],
    [
        'delete',
        async () => {
            await openItem();
            await press(button('vault_pages.action.delete'));
            loginEnds();
            await inDialog('alertdialog', 'vault_pages.delete.confirm');
        },
    ],
    [
        'stop a share',
        async () => {
            await open(
                'patient/vault/shares',
                '/app/people/p1/vault/shares',
                shares,
            );
            loginEnds();
            await press(
                screen.getAllByRole('button', {
                    name: new RegExp(w('en', 'vault_pages.shares.stop')),
                })[0],
            );
        },
    ],
    [
        'turn a page whose links are old',
        async () => {
            await open(
                'patient/vault/item',
                '/app/people/p1/vault/items/i1',
                // One minute before their end the links are not used: these are old at once.
                { ...item, linkMinutes: 1 },
            );
            // Shown: the page has nothing more to ask for by itself.
            await expect
                .poll(() => {
                    const picture = document.querySelector(
                        `img[src="${PICTURE}"]`,
                    ) as HTMLImageElement | null;

                    return picture?.complete === true && picture.naturalWidth;
                })
                .toBeGreaterThan(0);
            loginEnds();
            await press(button('vault_pages.viewer.next'));
        },
        false,
    ],
    [
        'the question of the open page of a doctor',
        async () => {
            const { props } =
                vaultPageStates['console/shared-records/item'].full;
            await open(
                'console/shared-records/item',
                '/console/shared-records/p1/items/i1',
                { ...props, secondsLeft: 1 },
            );
            loginEnds();
        },
        false,
    ],
];

it.each(
    [360, 1280].flatMap((width) =>
        presses.map(
            ([name, act, withFocus = true]) =>
                [width, name, act, withFocus] as const,
        ),
    ),
)(
    '%i px: the sign-in page opens at its top after: %s',
    async (width, _name, act, withFocus) => {
        await browser.viewport(width, 740);
        const realFetch = window.fetch;

        try {
            await act();
            await expectSignInAtItsTop(withFocus);
        } finally {
            window.fetch = realFetch;
        }
    },
);

// Chosen papers, a doctor and an end live on this page only (verify-WP-18, "Known"): whoever signs in again must not choose anew.
it.each([360, 1280])(
    '%i px: "Yes, share" after the end of the login keeps the choice, and shares it after the sign-in in a new tab',
    async (width) => {
        await browser.viewport(width, 740);
        const realFetch = window.fetch;

        try {
            await askToShare();
            loginEnds();
            await inDialog('alertdialog', 'vault_pages.share.confirm');

            const alert = await screen.findByRole('alert');
            expect(alert).toHaveTextContent(w('en', 'auth.signed_out'));
            expect(alert).toHaveTextContent(
                w('en', 'vault_pages.signed_out_hint'),
            );
            expect(within(alert).getByRole('link')).toHaveAttribute(
                'target',
                '_blank',
            );
            expect(screen.queryByRole('alertdialog')).toBeNull();
            expect(window.location.pathname).toBe(
                '/app/people/p1/vault/shares/new',
            );
            expect(
                screen.getAllByRole('checkbox', { checked: true }),
            ).toHaveLength(1);
            expect(screen.getAllByRole('radio')[0]).toBeChecked();
            expect(screen.getByText(/Dr. Salma Karim/)).toBeVisible();
            // Where the reader goes on.
            await expect
                .poll(() => document.activeElement)
                .toBe(button('vault_pages.share.next'));

            next = {
                page: pageOf(
                    'patient/vault/shares',
                    '/app/people/p1/vault/shares',
                    shares,
                ),
            };
            await press(button('vault_pages.share.next'));
            await inDialog('alertdialog', 'vault_pages.share.confirm');
            await expect
                .poll(() => window.location.pathname)
                .toBe('/app/people/p1/vault/shares');
        } finally {
            window.fetch = realFetch;
        }
    },
);
