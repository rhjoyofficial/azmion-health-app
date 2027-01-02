// A phone that a family shares: when the session is over, the Back button shows no earlier page (config/inertia.php, 'history').
// One place does it for the whole app. The lists below are the rule: which answers say that the session is over, and which
// refuse something while the person is still signed in.
import { readFileSync, readdirSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { router } from '@inertiajs/core';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { playServer } from '@/kit/test/played-server';
import type { PlayedAnswer } from '@/kit/test/played-server';
// Loaded by app.tsx: this alone must start it.
import '@/kit/theme/kit-root';
import { SIGN_IN_PAGES, noteAnswer, noteRedirect } from './forget-history';

// The whole client is the real one here.
vi.unmock('@inertiajs/react');

const HERE = '/app/people/p1/bookings/b1';
/** The key that makes the earlier pages of this tab readable (Inertia keeps it in the session storage). */
const KEY = 'historyKey';
const readable = () => window.sessionStorage.getItem(KEY) !== null;
const swap = vi.fn(async () => {});

const pageOf = (component: string, url = HERE, props: object = {}) =>
    ({
        component,
        url,
        props: { errors: {}, ...props },
        version: 'v1',
        flash: {},
        rescuedProps: [],
    }) as never;

beforeEach(async () => {
    window.history.replaceState({}, '', HERE);
    window.sessionStorage.setItem(KEY, '[1]');
    router.init({
        initialPage: pageOf('patient/booking/steps'),
        resolveComponent: (name: string) => Promise.resolve(name as never),
        swapComponent: swap as never,
    });
    await vi.waitFor(() => expect(swap).toHaveBeenCalled());
    swap.mockClear();
});

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
});

type Case = [what: string, answer: PlayedAnswer, forgets: boolean];

const refused = (
    what: string,
    status: number,
    code: string,
    forgets: boolean,
): Case => [
    `${status} ${what}`,
    { status, body: JSON.stringify({ code }) },
    forgets,
];

/** Every 401 of the web pages means "nobody is signed in" or "the login of this device was ended" (app/, read on 25 Dec 2026). */
const refusals: Case[] = [
    refused('nobody is signed in any more', 401, '', true),
    refused('the login of this device was ended', 401, 'token_revoked', true),
    refused('the cookies of the session are gone', 419, '', true),
    // Still signed in: a wrong PIN, a code, a lock of the PIN, a step-up, a missing right.
    refused('a wrong PIN', 422, 'pin_invalid', false),
    refused('a wrong code of the authenticator', 422, 'totp_invalid', false),
    refused('too many wrong PINs', 423, 'pin_locked', false),
    refused('a step-up is asked for', 403, 'step_up_required', false),
    refused('an account of another area', 403, 'wrong_surface', false),
    refused('an address that ran out', 403, '', false),
    refused('not found', 404, '', false),
    refused('somebody else was faster', 409, 'stale_write', false),
    refused('too often', 429, '', false),
    refused('the server is broken', 500, '', false),
    refused('the server is closed', 503, '', false),
];

describe('an answer to the client of Inertia', () => {
    it.each<Case>([
        ...SIGN_IN_PAGES.map((name): Case => [
            `the page ${name}`,
            { page: pageOf(name, '/sign-in') },
            true,
        ]),
        [
            'a page that only speaks of the sign-in',
            {
                page: pageOf('patient/home', HERE, {
                    about: SIGN_IN_PAGES[0],
                }),
            },
            false,
        ],
        [
            'back to the page with "wrong PIN"',
            {
                page: pageOf('patient/booking/steps', HERE, {
                    problem: { code: 'pin_invalid' },
                }),
            },
            false,
        ],
        ...refusals,
    ])(
        '%s: goes on as before, and the earlier pages are forgotten or not',
        async (_what, answer, forgets) => {
            const asked = playServer(() => answer);
            const shown = vi.fn();
            const refusedWith = vi.fn((_response: { status: number }) => false);

            router.post(
                HERE,
                {},
                {
                    onSuccess: shown,
                    onHttpException: refusedWith as never,
                },
            );
            await vi.waitFor(() =>
                expect(
                    shown.mock.calls.length + refusedWith.mock.calls.length,
                ).toBe(1),
            );

            expect(readable()).toBe(!forgets);
            // The answer came through, the page stayed or changed as the server said, and nothing else was asked.
            expect(refusedWith.mock.lastCall?.[0].status).toBe(
                answer.page ? undefined : answer.status,
            );
            expect(swap).toHaveBeenCalledTimes(answer.page ? 1 : 0);
            expect(asked).toEqual([{ method: 'POST', path: HERE }]);
        },
    );
});

describe('an answer to a plain request', () => {
    function answerFrom(path: string, status: number, redirected = false) {
        const answer = new Response('{}', { status });

        Object.defineProperties(answer, {
            url: { value: `${window.location.origin}${path}` },
            redirected: { value: redirected },
        });

        return answer;
    }

    it.each([
        ...refusals.map(
            ([what, { status = 200 }, forgets]) =>
                [
                    what,
                    answerFrom('/admin/settings/x/preview', status),
                    forgets,
                ] as const,
        ),
        // fetch() follows the way to the sign-in page by itself: it ends as a 200.
        ...['app', 'console', 'admin'].map(
            (area) =>
                [
                    `sent on to the sign-in page of ${area}`,
                    answerFrom(`/${area}/sign-in`, 200, true),
                    true,
                ] as const,
        ),
        [
            'sent on to another page',
            answerFrom('/app/people', 200, true),
            false,
        ] as const,
        [
            'a 200 without an address (a stand-in in a test)',
            new Response('{}'),
            false,
        ] as const,
        // The routes of the phone app know only tokens: they refuse a browser with 401 although its person is signed in.
        [
            'a 401 of a route of the phone app',
            answerFrom('/api/v1/me', 401),
            false,
        ] as const,
    ])('%s', (_what, answer, forgets) => {
        expect(noteAnswer(answer)).toBe(forgets);

        expect(readable()).toBe(!forgets);
        expect(answer.bodyUsed).toBe(false);
    });
});

describe('an address that sends on only when the login is over', () => {
    it.each([
        ['opaqueredirect', true],
        ['basic', false],
    ])('an answer of the type %s says so: %s', (type, forgets) => {
        const answer = new Response(null);

        Object.defineProperty(answer, 'type', { value: type });

        expect(noteRedirect(answer)).toBe(forgets);
        expect(readable()).toBe(!forgets);
    });
});

describe('one rule, one place', () => {
    const root = resolve('resources/js');
    const name = (file: string) => relative(root, file).replaceAll('\\', '/');
    const sources = readdirSync(root, { recursive: true, encoding: 'utf8' })
        .map((file) => join(root, file))
        .filter(
            (file) =>
                /\.tsx?$/.test(file) &&
                !/\.test\.tsx?$/.test(file) &&
                !file.endsWith('.d.ts') &&
                !name(file).startsWith('kit/test/'),
        );
    const filesWith = (what: RegExp) =>
        sources
            .filter((file) => what.test(readFileSync(file, 'utf8')))
            .map(name)
            .sort();

    it('knows the sign-in page of every area there is', () => {
        expect([...SIGN_IN_PAGES].sort()).toEqual(
            sources
                .map(name)
                .filter((file) => /^pages\/.*\/sign-in\.tsx$/.test(file))
                .map((file) => file.replace(/^pages\/|\.tsx$/g, ''))
                .sort(),
        );
    });

    it('nobody else tells the browser to forget', () => {
        expect(filesWith(/clearHistory/)).toEqual(['lib/forget-history.ts']);
    });

    it('every plain request shows its answer to it', () => {
        // Files of our own build, the same for everybody: they know no session.
        const withoutSession = [
            'kit/content/pdf-engine.ts',
            'kit/i18n/messages.ts',
            // The form of the contact page: that address has no session, so its answer says nothing about one.
            'site/send-json.ts',
            // Says that a page broke, to an address anybody may write to (PolicyReportController): nobody reads the answer.
            'kit/theme/page-guard.tsx',
        ];
        const asking = filesWith(/\bfetch\((?!\))/);

        expect(asking).toEqual(expect.arrayContaining(withoutSession));
        expect(asking.filter((file) => !withoutSession.includes(file))).toEqual(
            filesWith(/\bnoteAnswer\((?!response: Response)/),
        );
    });
});
