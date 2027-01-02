// app.tsx itself, with the real Inertia, through the areas in one session (plan-WP-10, lead decision K5):
// patient, website, console, staff, a language switch, back to the patient. The words of an area are there
// when its page shows, each area is asked for once, and no state of the page holds a key.
import { http, router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import { expect, it, vi } from 'vite-plus/test';
import { loadMessages } from '@/kit/i18n/messages';
import { appIsAtRest } from '@/kit/test/app-at-rest';
import { messagesFor } from '@/kit/test/render';
import { siteContentProps } from '@/kit/test/site-fixtures-content';
import { siteProps } from '@/kit/test/site-props';
import { emptyHome } from '@/pages/patient/home-fixtures';
import type { Locale } from '@/types/ui-kit';

// The setup file replaces Inertia; this test is about the real one.
vi.mock('@inertiajs/react', (importOriginal) => importOriginal());
vi.mock('@laravel/echo-react', () => ({ configureEcho: () => undefined }));
vi.mock('@/kit/i18n/messages', async (importOriginal) => {
    const original =
        await importOriginal<typeof import('@/kit/i18n/messages')>();

    return { ...original, loadMessages: vi.fn(original.loadMessages) };
});

const COMPONENTS: Record<string, string> = {
    '/app': 'patient/home',
    '/bn/faq': 'website/faq',
    '/console': 'console/home',
    '/admin': 'admin/home',
};
let locale: Locale = 'bn';

function serve(path: string) {
    const shared = siteProps(locale);

    return {
        component: COMPONENTS[path]!,
        url: path,
        version: null,
        props: {
            ...shared,
            auth: {
                user: { id: 'u1', name: 'Morium Khatun' },
                permissions: ['foundation.menus.read_own'],
            },
            sidebar: 'expanded',
            ...emptyHome,
            day: null,
            roles: [
                { code: 'ADM', name: 'Admin' },
                { code: 'OPS', name: 'Operations' },
            ],
            activeRole: 'ADM',
            actions: { setActiveRole: '/admin/active-role' },
            lateEmergencies: null,
            ...(path === '/bn/faq' ? siteContentProps('bn').faq : {}),
        },
    };
}

const word = (key: string) => messagesFor(locale)[key]!;
const inMenu = (key: string) =>
    screen.findAllByRole('link', { name: word(key) }, { timeout: 20_000 });
const asked = () => vi.mocked(loadMessages).mock.calls.map(String);

it('patient, website, console, staff in two languages, patient', async () => {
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
    document.documentElement.lang = 'bn';
    window.history.replaceState(null, '', '/app');
    const page = document.createElement('script');
    page.type = 'application/json';
    page.dataset.page = 'app';
    page.textContent = JSON.stringify(serve('/app'));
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
    new MutationObserver(() => {
        const labels = [...place.querySelectorAll('[aria-label]')].map((node) =>
            node.getAttribute('aria-label'),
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

    await import('./app');
    await inMenu('nav.patient.account');
    // The home of a patient has a shorter list of words than the pages behind it (WP-26).
    expect.soft(asked()).toEqual(['bn,patient_home']);

    router.visit('/bn/faq');
    await screen.findByRole(
        'heading',
        { level: 1, name: siteContentProps('bn').faq.seo.title },
        { timeout: 20_000 },
    );
    expect.soft(asked()).toEqual(['bn,patient_home', 'bn,site']);

    router.visit('/console');
    await inMenu('nav.console.today');
    expect.soft(asked().slice(2)).toEqual(['bn,console']);

    router.visit('/admin');
    await inMenu('admin_nav.home');
    expect.soft(asked().slice(3)).toEqual(['bn,admin']);

    // The language switch comes back to the same page in the other language.
    locale = 'en';
    router.visit('/admin');
    await inMenu('admin_nav.home');
    expect.soft(asked().slice(4)).toEqual(['en,admin']);

    // Back in Bangla: nothing is asked again.
    locale = 'bn';
    router.visit('/app');
    await inMenu('nav.patient.account');
    expect.soft(asked().slice(5)).toEqual([]);

    expect([...keys]).toEqual([]);
    await appIsAtRest();
}, 60_000);
