// A wrong PIN is told in the dialog that asked for it (third walk of 26 Dec, W2): the page behind it moved to its top and said it
// too, and kept the red box after "Cancel". With the REAL client of Inertia, because it is the client that gives the page its answer.
import { createInertiaApp, router } from '@inertiajs/react';
import { screen, waitFor, within } from '@testing-library/react';
import { afterAll, beforeAll, describe, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { TooltipProvider } from '@/components/ui/tooltip';
import {
    AccountPage,
    useAccountRun,
    usePlainRun,
} from '@/kit/accounts/account-page';
import { pressByHand } from '@/kit/test/browser-hand';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import { siteProps } from '@/kit/test/site-props';
import { vaultPageStates } from '@/kit/test/vault-pages';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import PatientSecurity from '../settings/security';
import VaultItem from './item';

/** Where a window has just stood, a press within half a second is no press. */
const clickByHand = (element: Element) =>
    pressByHand(browser.elementLocator(element));

vi.unmock('@inertiajs/react');

type Problem = { code: string; minutes: null; triesLeft: null } | null;

const item = vaultPageStates['patient/vault/item'].full.props;
const stepUpUrl = item.own!.stepUp.url;
const wrong = { code: 'pin_invalid', minutes: null, triesLeft: null };
const asks = { ...wrong, code: 'step_up_required' };

const security = {
    surface: 'patient_web',
    phoneMasked: '*******678',
    twoStep: {
        enabled: true,
        method: 'pin',
        mayDisable: true,
        totpAvailable: false,
        totpRecommended: false,
        recoveryCodesLeft: null,
    },
    devices: [],
    stepUpMinutes: 10,
    recoveryCodes: null,
    totpEnrolment: null,
    actions: {
        disableTwoStep: '/s/two-step/disable',
        enableTwoStep: '/s/two-step/enable',
        enableTwoStepCode: '/s/two-step/enable/code',
        changePin: '/s/pin',
        revokeDevice: {},
        signOutOthers: '/s/devices/sign-out-others',
        startPhoneChange: '/s/phone',
        totpStart: null,
        totpConfirm: null,
        recoveryCodes: null,
        stepUp: stepUpUrl,
    },
};

/** An Account page with a sensitive button, and a form of its own that asks for a PIN too. */
function Account({ problem }: { problem: Problem }) {
    const { run, dialog } = useAccountRun({
        url: stepUpUrl,
        method: 'pin',
        minutes: 10,
    });
    const plain = usePlainRun();

    return (
        <AccountPage title="Account" problem={problem} dialog={dialog}>
            <button
                type="button"
                onClick={() => plain({ method: 'post', url: '/own-pin' })}
            >
                Own form
            </button>
            <button
                type="button"
                onClick={() => run({ method: 'post', url: '/sensitive' })}
            >
                Sensitive
            </button>
        </AccountPage>
    );
}

const places = [
    {
        name: 'a paper',
        component: 'patient/vault/item',
        url: '/app/people/p1/vault/items/i1',
        props: (problem: Problem) => ({
            ...item,
            own: { ...item.own!, problem },
        }),
        press: async () => {
            await clickByHand(
                screen.getByRole('button', {
                    name: w('en', 'vault_pages.action.delete'),
                }),
            );
            await clickByHand(
                within(await screen.findByRole('alertdialog')).getByRole(
                    'button',
                    { name: w('en', 'vault_pages.delete.confirm') },
                ),
            );
        },
    },
    {
        name: 'an Account page',
        component: 'account',
        url: '/app/account',
        props: (problem: Problem) => ({ problem }),
        press: () =>
            clickByHand(screen.getByRole('button', { name: 'Sensitive' })),
    },
    {
        name: 'the security page',
        component: 'patient/settings/security',
        url: '/app/settings/security',
        props: (problem: Problem) => ({ ...security, problem }),
        press: async () => {
            const field = () => screen.queryByLabelText(/New phone number/);

            // The form stays open with what was typed while the dialog asks.
            if (field() === null) {
                await clickByHand(
                    screen.getByRole('button', { name: 'Change phone number' }),
                );
                await userEvent.type(field()!, '01712345679');
            }

            await clickByHand(
                screen.getByRole('button', { name: 'Send code' }),
            );
        },
    },
];
const pages: Record<string, unknown> = {
    'patient/settings/security': PatientSecurity,
    'patient/vault/item': VaultItem,
    account: Account,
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
let next: object = {};
let asked: { method: string; path: string }[] = [];

const dialog = () =>
    screen.findByRole('alertdialog', {
        name: w('en', 'auth.confirm_it_is_you'),
    });
const wrongWords = w('en', 'auth_errors.pin_invalid');
/** How often the page itself says it. Behind an open dialog it is hidden from the roles. */
const saidByThePage = () =>
    [...document.querySelectorAll('[role=alert]')].filter(
        (alert) =>
            alert.closest('[role=alertdialog]') === null &&
            alert.textContent?.includes(wrongWords),
    ).length;

beforeAll(async () => {
    await preloadMessages('en', 'patient');
    window.history.replaceState(null, '', '/start');
    asked = playServer(() => ({ page: next }));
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
    await screen.findByText('Start');
});

afterAll(() => {
    vi.unstubAllGlobals();
    window.history.replaceState(null, '', startUrl);
});

type Place = (typeof places)[number];

const answers = (place: Place) => (problem: Problem) => {
    next = pageOf(place.component, place.url, place.props(problem));
};

async function open(place: Place) {
    next = pageOf('start', '/start');
    router.visit('/start');
    await screen.findByText('Start');
    answers(place)(null);
    router.visit(place.url);
    await expect.poll(() => window.location.pathname).toBe(place.url);
    await waitFor(() => expect(screen.queryByText('Start')).toBeNull());
}

describe.each(places)('a wrong PIN on $name', (place) => {
    const answer = answers(place);
    const type = async (pin: string) =>
        userEvent.type((await dialog()).querySelector('input')!, pin);

    it('is told in the dialog only, and the page keeps its place, also after Cancel and after the right PIN', async () => {
        await open(place);
        document.getElementById('app')!.style.paddingTop = '1500px';
        document.getElementById('app')!.style.paddingBottom = '900px';
        window.scrollTo(0, 1400);
        answer(asks);
        await place.press();
        await dialog();
        const before = window.scrollY;
        expect(before).toBeGreaterThan(300);

        // Twice the same: the second answer is equal to the first.
        for (const pin of ['111111', '222222']) {
            answer(wrong);
            await type(pin);
            await waitFor(async () =>
                expect(await dialog()).toHaveTextContent(wrongWords),
            );
            expect(saidByThePage()).toBe(0);
            expect(window.scrollY).toBe(before);
        }

        await clickByHand(
            within(await dialog()).getByRole('button', {
                name: w('en', 'common.actions.cancel'),
            }),
        );
        await expect.poll(() => screen.queryByRole('alertdialog')).toBeNull();
        expect(saidByThePage()).toBe(0);
        expect(window.scrollY).toBe(before);

        answer(asks);
        await place.press();
        answer(wrong);
        await type('333333');
        await waitFor(async () =>
            expect(await dialog()).toHaveTextContent(wrongWords),
        );
        answer(null);
        const sent = asked.length;
        await type('482913');
        // The PIN and the write again.
        await expect.poll(() => asked.length).toBe(sent + 2);
        await expect.poll(() => screen.queryByRole('alertdialog')).toBeNull();
        expect(saidByThePage()).toBe(0);
    });
});

it('is told by the page when its own form was refused, also right after the same words in the dialog', async () => {
    const [, account] = places;
    const answer = answers(account);
    await open(account);
    answer(asks);
    await account.press();
    answer(wrong);
    await userEvent.type((await dialog()).querySelector('input')!, '111111');
    await waitFor(async () =>
        expect(await dialog()).toHaveTextContent(wrongWords),
    );
    await clickByHand(
        within(await dialog()).getByRole('button', {
            name: w('en', 'common.actions.cancel'),
        }),
    );
    await expect.poll(() => screen.queryByRole('alertdialog')).toBeNull();

    await clickByHand(screen.getByRole('button', { name: 'Own form' }));
    await expect.poll(saidByThePage).toBe(1);
});
