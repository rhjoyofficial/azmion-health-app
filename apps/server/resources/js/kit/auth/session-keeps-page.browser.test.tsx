// The login is over while words stand on a page. With the REAL client of Inertia, as only that shows what becomes of the page: a
// save that was too late is sent back (419, ErrorPages) and from there on to the sign-in page, which took the place of the form.
// The answers are those of LostStepNoticeTest.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import { afterAll, afterEach, beforeAll, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import {
    PAGE as STEPS,
    consentStep,
    stepsPage,
} from '@/kit/booking/test-fixtures';
import { sendAction } from '@/kit/auth/step-up-dialog';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { pressByHand } from '@/kit/test/browser-hand';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import type { Asked, PlayedAnswer } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import BookingSteps from '@/pages/patient/booking/steps';

vi.unmock('@inertiajs/react');

const FORM = '/app/form';
const WORDS = 'Fever since Friday';
const startUrl = window.location.href;
const realFetch = window.fetch;

function FormPage() {
    return (
        <AuthWorkArea surface="patient_web" title="Form" activeKey="home">
            <textarea aria-label="Story" />
            <button
                onClick={() => sendAction({ method: 'put', url: '/app/story' })}
            >
                Save
            </button>
            <button onClick={() => router.reload({ only: ['list'] })}>
                Look again
            </button>
            <button onClick={() => router.visit('/app/other')}>Go on</button>
            <button onClick={() => router.post('/app/withdraw')}>
                Withdraw
            </button>
        </AuthWorkArea>
    );
}

const pages: Record<string, unknown> = {
    'patient/form': FormPage,
    'patient/other': () => <h1>The other page</h1>,
    'patient/booking/steps': BookingSteps,
    'patient/auth/sign-in': () => <h1>The sign-in page</h1>,
};

const session = {
    idleMinutes: 30,
    warnBeforeSeconds: 120,
    keepaliveUrl: '/session/keepalive',
    signOutUrl: '/sign-out',
};
const pageOf = (component: string, url: string, props: object = {}) =>
    serverPage(component, url, { sessionTimeout: session, ...props });
const signIn = (notice: string | null) => ({
    page: pageOf('patient/auth/sign-in', '/app/sign-in', { notice }),
});

let isSignedIn = true;
/** What the server says to everything but the opening of a page. */
let answer: () => PlayedAnswer = () => ({ status: 422 });
let asked: Asked[] = [];

async function open(component: string, url: string, props: object = {}) {
    isSignedIn = true;
    let isOpening = true;
    asked = playServer(() =>
        isOpening ? { page: pageOf(component, url, props) } : answer(),
    );
    await openPage(url);
    await expect.poll(() => document.querySelector('textarea')?.value).toBe('');
    isOpening = false;
    asked.length = 0;
}

beforeAll(async () => {
    await browser.viewport(360, 800);
    window.fetch = (async (input: RequestInfo | URL, init?: RequestInit) =>
        input === '/session/keepalive'
            ? isSignedIn
                ? Response.json({ secondsLeft: 1800 })
                : new Response('{}', { status: 419 })
            : realFetch(input, init)) as typeof fetch;
    window.history.replaceState(null, '', '/app/other');
    await startApp(pages, pageOf('patient/other', '/app/other'));
});

afterEach(() => vi.unstubAllGlobals());

afterAll(() => {
    window.fetch = realFetch;
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

const press = (name: string | RegExp) =>
    pressByHand(browser.elementLocator(screen.getByRole('button', { name })));

/** The window over the page, with the words of the page under it. */
async function expectKept(url: string) {
    expect(
        await screen.findByRole('dialog', { name: w('en', 'auth.signed_out') }),
    ).toBeVisible();
    expect(
        screen.getByRole('link', {
            name: new RegExp(w('en', 'auth.sign_in_again')),
        }),
    ).toHaveAttribute('target', '_blank');
    expect(document.querySelector('textarea')).toHaveValue(WORDS);
    expect(window.location.pathname).toBe(url);
}

it('the form before a consult: a save that comes after the end keeps the words, and is pressed again after the sign-in', async () => {
    answer = () =>
        isSignedIn ? { status: 422 } : signIn('signed_out_unsaved');
    await open('patient/booking/steps', STEPS, {
        ...stepsPage,
        consent: { ...consentStep, state: 'given', giveUrl: null },
    });
    await userEvent.fill(
        await screen.findByRole('textbox', { name: /What is wrong/ }),
        WORDS,
    );

    isSignedIn = false;
    await press('Practice: the payment worked');
    await expectKept(STEPS);
    expect(screen.getByRole('dialog')).toHaveTextContent(
        w('en', 'auth.session.step_lost'),
    );
    expect(asked).toHaveLength(1);

    // Signed in beside it.
    isSignedIn = true;
    await press(w('en', 'auth.session.go_on'));
    await expect.poll(() => screen.queryByRole('dialog')).toBeNull();
    expect(document.querySelector('textarea')).toHaveValue(WORDS);
    // The server takes it now, and the page goes on.
    answer = () => ({ page: pageOf('patient/other', '/app/other') });
    await press('Practice: the payment worked');
    expect(await screen.findByText('The other page')).toBeVisible();
    expect(asked).toHaveLength(2);
});

it('a part of the page that is asked for again keeps the words too', async () => {
    answer = () => signIn('signed_out_idle');
    await open('patient/form', FORM);
    await userEvent.fill(screen.getByRole('textbox'), WORDS);

    isSignedIn = false;
    await press('Look again');
    await expectKept(FORM);
    expect(screen.getByRole('dialog')).not.toHaveTextContent(
        w('en', 'auth.session.step_lost'),
    );
});

it.each([
    ['nothing is typed', false, 'Save', 'signed_out_unsaved'],
    ['the person goes to another page', true, 'Go on', 'signed_out_idle'],
    ['the write itself ends the login', true, 'Withdraw', null],
])('the sign-in page comes when %s', async (_when, isTyped, button, notice) => {
    answer = () => signIn(notice);
    await open('patient/form', FORM);
    isSignedIn = false;

    if (isTyped) {
        await userEvent.fill(screen.getByRole('textbox'), WORDS);
    }

    await press(button);

    expect(await screen.findByText('The sign-in page')).toBeVisible();
    expect(screen.queryByRole('dialog')).toBeNull();
});

it('signing out is never held up', async () => {
    answer = () => signIn('signed_out');
    await open('patient/form', FORM);
    await userEvent.fill(screen.getByRole('textbox'), WORDS);
    router.post('/sign-out');

    expect(await screen.findByText('The sign-in page')).toBeVisible();
});
