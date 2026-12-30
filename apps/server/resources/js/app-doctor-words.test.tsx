// app.tsx itself, with the real Inertia, through the pages of the doctors in one session: an applicant signs up,
// a doctor looks at the shifts, the staff open an application, in the two languages. The words of an area are
// there when its page shows, each area is asked for once, and no state of any page holds a key.
import { http, router } from '@inertiajs/react';
import { screen, waitFor } from '@testing-library/react';
import { expect, it, vi } from 'vite-plus/test';
import { rosterPage, shiftsPage } from '@/kit/doctors/roster-samples';
import { loadMessages } from '@/kit/i18n/messages';
import {
    consentProps,
    credentialsProps,
    formProps,
    profileProps,
    statusProps,
} from '@/kit/test/doctor-own-fixtures';
import {
    doctorPage,
    ownOffers,
    specialitiesPage,
} from '@/kit/test/fee-fixtures';
import { progressBarIsGone } from '@/kit/test/progress-bar';
import { messagesFor } from '@/kit/test/render';
import { siteProps } from '@/kit/test/site-props';
import { account, earnings } from '@/pages/console/earnings/samples';
import type { Locale } from '@/types/ui-kit';

// The setup file replaces Inertia; this test is about the real one.
vi.mock('@inertiajs/react', (importOriginal) => importOriginal());
vi.mock('@laravel/echo-react', () => ({ configureEcho: () => undefined }));
vi.mock('@/kit/i18n/messages', async (importOriginal) => {
    const original =
        await importOriginal<typeof import('@/kit/i18n/messages')>();

    return { ...original, loadMessages: vi.fn(original.loadMessages) };
});

const signUp = {
    isOpen: true,
    step: 'phone',
    documentsNeeded: [{ bn: 'জাতীয় পরিচয়পত্র', en: 'National ID card' }],
    phoneMasked: null,
    codeLength: 6,
    resendAfterSeconds: 0,
    problem: null,
    devMessagesUrl: null,
    actions: {
        sendCode: '/console/sign-up/code',
        verifyCode: '/console/sign-up/verify',
        signIn: '/console/sign-in',
    },
};
const PAGES: Record<string, { component: string; props: object }> = {
    '/console/sign-up': { component: 'console/sign-up/start', props: signUp },
    '/console/application': {
        component: 'console/application/form',
        props: formProps,
    },
    '/console/application/status': {
        component: 'console/application/status',
        props: statusProps,
    },
    '/console/credentials': {
        component: 'console/credentials/index',
        props: credentialsProps,
    },
    '/console/consent/doctor': {
        component: 'console/consent/doctor',
        props: consentProps,
    },
    '/console/profile': {
        component: 'console/profile/edit',
        props: profileProps,
    },
    '/console/fee-offers': {
        component: 'console/fee-offers/index',
        props: ownOffers,
    },
    '/console/shifts': {
        component: 'console/shifts/index',
        props: shiftsPage,
    },
    '/console/earnings': {
        component: 'console/earnings/index',
        props: earnings,
    },
    '/console/earnings/account': {
        component: 'console/earnings/account',
        props: account,
    },
    '/console/gone': { component: 'error', props: { status: 404 } },
    '/admin/roster': { component: 'admin/roster/index', props: rosterPage },
    '/admin/doctors/d-1': {
        component: 'admin/doctors/show',
        props: doctorPage(),
    },
    '/admin/specialities': {
        component: 'admin/specialities/index',
        props: specialitiesPage,
    },
};
const PERMISSIONS = [
    'doctors.duty_status.set_own',
    'doctors.schedule.edit_own',
    'doctors.credentials.upload_own',
    'doctors.application.submit_own',
    'doctors.roster.manage',
];
let locale: Locale = 'bn';

function serve(path: string) {
    const { component, props } = PAGES[path]!;

    return {
        component,
        url: path,
        version: null,
        props: {
            ...siteProps(locale),
            auth: {
                user: { id: 'u1', name: 'Morium Khatun' },
                permissions: PERMISSIONS,
            },
            sidebar: 'expanded',
            stepUp: null,
            sessionTimeout: null,
            ...props,
        },
    };
}

const asked = () => vi.mocked(loadMessages).mock.calls.map(String);

it('sign-up, application, console, error page and staff, in two languages', async () => {
    // The app draws by itself here, not inside a test helper.
    (
        globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
    ).IS_REACT_ACT_ENVIRONMENT = false;
    vi.spyOn(window, 'scrollTo').mockImplementation(() => undefined);
    http.setClient({
        request: ({ url }) =>
            Promise.resolve({
                status: 200,
                headers: { 'x-inertia': 'true' },
                data: JSON.stringify(
                    serve(new URL(url, window.location.href).pathname),
                ),
            }),
    });
    const [first, ...rest] = Object.keys(PAGES) as [string, ...string[]];
    document.documentElement.lang = 'bn';
    window.history.replaceState(null, '', first);
    const page = document.createElement('script');
    page.type = 'application/json';
    page.dataset.page = 'app';
    page.textContent = JSON.stringify(serve(first));
    const place = document.createElement('div');
    place.id = 'app';
    document.body.append(page, place);

    // A key is a text or a label that starts with the name of a word file and holds a dot, no space.
    const names = [
        ...new Set(
            Object.keys(messagesFor('bn')).map((key) => key.split('.')[0]!),
        ),
    ];
    const aKey = new RegExp(
        `(?<![\\w@/.-])(${names.join('|')})\\.[a-z_]+`,
        'g',
    );
    const keys = new Set<string>();
    const shown = new Set<string>();
    new MutationObserver(() => {
        const labels = [...document.body.querySelectorAll('[aria-label]')].map(
            (node) => node.getAttribute('aria-label'),
        );
        [place.textContent, ...labels].forEach((text) =>
            (text?.match(aKey) ?? []).forEach((key) => keys.add(key)),
        );
    }).observe(place, {
        childList: true,
        subtree: true,
        characterData: true,
        attributes: true,
    });

    /** The page is there: its own heading, in the language of the visit. */
    const arrived = async (path: string) => {
        await waitFor(
            () => {
                expect(window.location.pathname).toBe(path);
                expect(document.documentElement.lang).toBe(locale);
                const heading = screen.getAllByRole('heading', { level: 1 })[0];
                expect(heading).toHaveTextContent(/\S/u);
                expect(shown).not.toContain(
                    `${locale} ${place.textContent.slice(0, 4000)}`,
                );
            },
            { timeout: 20_000 },
        );
        shown.add(`${locale} ${place.textContent.slice(0, 4000)}`);
    };

    await import('./app');
    await arrived(first);
    expect.soft(asked()).toEqual(['bn,console']);

    for (const path of rest) {
        router.visit(path);
        await arrived(path);
    }

    // The error page has the short list of the website.
    expect.soft(asked()).toEqual(['bn,console', 'bn,site', 'bn,admin']);

    locale = 'en';

    for (const path of [...rest].reverse()) {
        router.visit(path);
        await arrived(path);
    }

    expect
        .soft(asked().slice(3))
        .toEqual(['en,admin', 'en,site', 'en,console']);
    expect(shown.size).toBe(1 + 2 * rest.length);
    expect([...keys]).toEqual([]);
    await progressBarIsGone();
}, 120_000);
