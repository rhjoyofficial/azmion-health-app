// A phone that a family shares. Somebody read a page of a patient, then wrote the form before the consult, and the session ended.
// The save is refused, the page and its words stay, and the Back button shows nothing of the page before. As in
// emergency-back.browser.test.tsx only a real browser with the real client of Inertia can prove it; only the server is played.
import { createInertiaApp, router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { TooltipProvider } from '@/components/ui/tooltip';
import {
    PAGE as STEPS,
    consentStep,
    stepsPage,
} from '@/kit/booking/test-fixtures';
import { areaOfThisTest } from '@/kit/test/area-words';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import BookingSteps from './steps';

vi.unmock('@inertiajs/react');

const SECRET = 'Rahima Khatun, penicillin';
const PATIENT = '/app/people/p1/health';
const startUrl = window.location.href;
const drawn: string[] = [];

function PatientPage({ about }: { about: string }) {
    drawn.push('patient');

    return <h1>{about}</h1>;
}

function SignInPage() {
    drawn.push('sign-in');

    return <h1>The sign-in page</h1>;
}

const pages: Record<string, unknown> = {
    'patient/health': PatientPage,
    'patient/booking/steps': BookingSteps,
    'patient/auth/sign-in': SignInPage,
};

function pageOf(component: string, url: string, props: object = {}) {
    return {
        component,
        url,
        version: null,
        encryptHistory: true,
        clearHistory: component === 'patient/auth/sign-in',
        flash: {},
        props: {
            errors: {},
            auth: { user: { id: 'u1', name: 'Rahima' }, permissions: [] },
            sidebar: 'expanded',
            sampleMode: false,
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
            ...props,
        },
    };
}

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('keeps the typed words and shows nothing of the patient on a step back after "Pay" met the end of the session', async () => {
    await browser.viewport(360, 800);
    await preloadMessages('en', areaOfThisTest());
    let ended = false;
    const asked = playServer(({ method, path }) => {
        if (ended) {
            return method === 'GET'
                ? { page: pageOf('patient/auth/sign-in', '/app/sign-in') }
                : { status: 419, body: 'Page Expired' };
        }

        return {
            page:
                path === PATIENT
                    ? pageOf('patient/health', PATIENT, { about: SECRET })
                    : pageOf('patient/booking/steps', STEPS, {
                          ...stepsPage,
                          consent: {
                              ...consentStep,
                              state: 'given',
                              giveUrl: null,
                          },
                      }),
        };
    });
    const mount = document.createElement('div');
    mount.id = 'app';
    document.body.append(mount);
    window.history.replaceState(null, '', PATIENT);
    await createInertiaApp({
        page: pageOf('patient/health', PATIENT, { about: SECRET }) as never,
        resolve: (name) => pages[name] as never,
        layout: () => KitRoot,
        progress: false,
        setup: ({ App, props }) => {
            render(
                <TooltipProvider delayDuration={0}>
                    <App {...props} />
                </TooltipProvider>,
                { container: mount },
            );
        },
    });
    const problem = () =>
        screen.findByRole('textbox', { name: /What is wrong/ });

    expect(await screen.findByText(SECRET)).toBeVisible();
    router.visit(STEPS);
    await problem();

    // While the session lives, a step back shows the page from the history, without the server. This is what must not happen
    // after the end, and it shows that this test would see it.
    const before = asked.length;
    window.history.back();
    expect(await screen.findByText(SECRET)).toBeVisible();
    window.history.forward();
    await userEvent.fill(await problem(), 'Fever since Friday');
    expect(asked).toHaveLength(before);

    ended = true;
    await userEvent.click(
        screen.getByRole('button', { name: 'Practice: the payment worked' }),
    );
    await expect.poll(() => asked.length).toBe(before + 1);
    // The words go to the server before the payment, and it is the save that meets the end of the session.
    expect(asked.at(-1)?.method).not.toBe('GET');
    // Whatever Inertia shows over the page: the words are under it.
    await new Promise((resolve) => setTimeout(resolve, 300));
    expect(document.querySelector('textarea')).toHaveValue(
        'Fever since Friday',
    );
    expect(asked).toHaveLength(before + 1);

    drawn.length = 0;
    asked.length = 0;
    window.history.back();

    // The words are still not saved, so the step back asks first, and until it is answered nothing is asked of the server.
    const leave = await screen.findByRole('button', {
        name: w('en', 'booking_steps.leave.go'),
        hidden: true,
    });
    expect(document.body.textContent).not.toContain(SECRET);
    expect(asked).toEqual([]);
    // Not with the mouse: the plain 419 of this test lies in a window of its own over the page.
    leave.click();

    expect(await screen.findByText('The sign-in page')).toBeInTheDocument();
    // Every drawing of a page is noted: not even for a moment.
    expect(drawn).not.toContain('patient');
    expect(asked).toEqual([{ method: 'GET', path: PATIENT }]);
    expect(document.body.textContent).not.toContain(SECRET);
});
