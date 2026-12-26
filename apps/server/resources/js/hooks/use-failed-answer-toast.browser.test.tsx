// A write that fails must never look as if it had worked (WALK-W23A-2, N1; WALK-W12A-2, A). The real client of Inertia under the whole
// app frame, and a server that is played as the real one answers (playedFailure): a stand-in that calls "failed" showed nothing for weeks.
import { router } from '@inertiajs/react';
import { useState } from 'react';
import {
    afterAll,
    afterEach,
    beforeAll,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { toast } from '@/kit/feedback/toast';
import { w } from '@/kit/test/lang-words';
import { playServer, playedFailure } from '@/kit/test/played-server';
import type { PlayedAnswer } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import ErrorScreen from '@/pages/error';
import type { Locale } from '@/types/ui-kit';

vi.unmock('@inertiajs/react');

const HERE = '/app/a-form';
const startUrl = window.location.href;
const text = () => document.body.textContent;
const say = (what: string, locale: Locale = 'en') =>
    w(locale, `feedback.failed_answer.${what}`);
const press = (name: string) =>
    userEvent.click(browser.getByRole('button', { name, exact: true }));

type Failure = { status: number; how?: PlayedAnswer };

let failure: Failure | null = null;
/** A stale save, and then the page itself fails: it is asked for with the options of the write. */
let failsAfterStale = false;
let locale: Locale = 'en';
let own: ((status: number) => boolean | void) | undefined;
/** The part of the page that is asked for in the background fails, whatever becomes of the rest. */
let rows: Failure | null = null;
/** A write waits for the line until this is done. */
let line: Promise<'dies' | void> | undefined;

/** Any page of the app: words, a window over it, and "it worked" in the way every page says it. */
function AnyForm() {
    const [isDone, setIsDone] = useState(false);
    const [isOpen, setIsOpen] = useState(true);

    return (
        <main>
            <h1>A form</h1>
            <label>
                Reason <textarea />
            </label>
            {isOpen ? <p>The window is open</p> : null}
            {isDone ? <p>It worked</p> : null}
            <button
                type="button"
                onClick={() =>
                    router.post(
                        '/app/a-form/save',
                        {},
                        {
                            onSuccess: () => {
                                setIsDone(true);
                                setIsOpen(false);
                            },
                            onHttpException: ({ status }) => own?.(status),
                            onNetworkError: () => own?.(0),
                        },
                    )
                }
            >
                Send
            </button>
            <button type="button" onClick={() => router.get('/app/elsewhere')}>
                Open
            </button>
            <button
                type="button"
                onClick={() => router.reload({ only: ['rows'] })}
            >
                Rows
            </button>
        </main>
    );
}

beforeAll(async () => {
    playServer((asked, headers) => {
        if (rows !== null && 'x-inertia-partial-data' in headers) {
            return rows.how ?? playedFailure(asked, headers, {}, rows.status);
        }
        if (line !== undefined && asked.method !== 'GET') {
            return {
                page: serverPage('patient/home', HERE, {}, { locale }),
                after: line,
            };
        }
        const isStart =
            asked.path === HERE && !('x-inertia-partial-data' in headers);

        return failure === null || (asked.method === 'GET' && isStart)
            ? {
                  page: serverPage('patient/home', HERE, {}, { locale }),
              }
            : ((failsAfterStale && asked.method === 'GET'
                  ? null
                  : failure.how) ??
                  playedFailure(
                      asked,
                      headers,
                      serverPage(
                          'error',
                          asked.path,
                          { status: failure.status },
                          { locale },
                      ),
                      failure.status,
                  ));
    });
    await startApp(
        { 'patient/home': AnyForm, error: ErrorScreen },
        serverPage('patient/home', HERE),
    );
});

afterEach(() => {
    failure = null;
    failsAfterStale = false;
    locale = 'en';
    own = undefined;
    rows = null;
    line = undefined;
    toast.dismiss();
    // The box of Inertia would lie over the next test.
    document.querySelector('dialog')?.remove();
});

afterAll(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

/** The page with typed words, and the server that fails from now on. */
async function typed(next: Failure) {
    await openPage(HERE);
    await expect.poll(text).toContain('A form');
    await userEvent.fill(document.querySelector('textarea')!, 'Because');
    await expect.poll(() => toasts().length).toBe(0);
    failure = next;
}

const toasts = () => [
    ...document.querySelectorAll('[data-testid="kit-toast"]'),
];

/** The page as it was, nobody said that it worked, and no box of Inertia lies over it. */
function nothingHappened() {
    expect(document.querySelector('h1')).toHaveTextContent('A form');
    expect(document.querySelector('textarea')).toHaveValue('Because');
    expect(text()).toContain('The window is open');
    expect(text()).not.toContain('It worked');
    expect(text()).not.toContain('Server Error');
    expect(document.querySelector('dialog, iframe')).toBeNull();
}

describe('a write', () => {
    it.each([
        [500, 'unknown'],
        [503, 'unknown'],
        // The web server in front of ours.
        [502, 'unknown'],
        [504, 'unknown'],
        [413, 'unknown'],
        [405, 'unknown'],
        [400, 'unknown'],
        [403, 'refused'],
        [404, 'refused'],
    ])(
        'that is answered with %i is not done, and says so',
        async (status, words) => {
            for (locale of ['en', 'bn'] as const) {
                await typed({ status });
                await press('Send');
                await expect.poll(text).toContain(say(words, locale));
                expect(toasts()).toHaveLength(1);
                expect(toasts()[0]).toHaveAttribute('data-tone', 'error');
                nothingHappened();
                toast.dismiss();
            }
        },
    );

    // Refused or saved, and sent on to a page: only that one fails, and for the server it is a page like any other. A payment was told
    // as "too many tries" so, although it had gone through.
    it.each([500, 503, 403, 404])(
        'is not known when the page behind it fails with %i',
        async (status) => {
            await typed({
                status,
                how: {
                    status,
                    page: serverPage('error', HERE, { status }),
                    isAfterRedirect: true,
                },
            });
            await press('Send');
            await expect.poll(text).toContain(say('unknown'));
            expect(toasts()).toHaveLength(1);
            nothingHappened();
        },
    );

    it.each([429, 401, 419])(
        'is not known when the page behind it is refused with %i',
        async (status) => {
            await typed({
                status,
                how: {
                    status,
                    type: 'application/problem+json',
                    body: JSON.stringify({ title: 'Try again in 12 minutes.' }),
                    isAfterRedirect: true,
                },
            });
            await press('Send');
            await expect.poll(text).toContain(say('unknown'));
            expect(text()).not.toContain('Try again in 12 minutes.');
            expect(toasts()).toHaveLength(1);
            nothingHappened();
        },
    );

    it('is not known when the line dies under it, and that is said once', async () => {
        for (locale of ['en', 'bn'] as const) {
            await typed({ status: 0 });
            line = Promise.resolve('dies');
            await press('Send');
            await expect.poll(text).toContain(say('unknown', locale));
            expect(toasts()).toHaveLength(1);
            nothingHappened();
            line = undefined;
            toast.dismiss();
        }
    });

    it('whose page speaks for itself about a dead line has only the words of its page', async () => {
        const heard: number[] = [];
        own = (status) => {
            heard.push(status);

            return false;
        };
        await typed({ status: 0 });
        line = Promise.resolve('dies');
        await press('Send');
        await expect.poll(() => heard).toEqual([0]);
        expect(toasts()).toEqual([]);
        nothingHappened();
    });

    // The reload of a list fails while a payment is on its way: nothing is known about the payment by that.
    it.each<[string, Failure]>([
        ['403', { status: 403 }],
        ['500', { status: 500 }],
        ['502', { status: 502 }],
        ['a dead line', { status: 0, how: { after: Promise.resolve('dies') } }],
    ])(
        'is not spoken of when something else fails meanwhile (%s)',
        async (_, other) => {
            let arrives = () => {};
            await typed({ status: 0 });
            line = new Promise<void>((resolve) => {
                arrives = resolve;
            });
            await press('Send');
            rows = other;
            await press('Rows');
            await expect.poll(text).toContain(say('not_opened'));
            expect(toasts()).toHaveLength(1);
            nothingHappened();
            arrives();
            await expect.poll(text).toContain('It worked');
            expect(text()).not.toContain(say('unknown'));
            expect(text()).not.toContain(say('refused'));
        },
    );

    // It was refused for certain, so also a page that is gone or not allowed any more must not look like "it worked".
    it.each([
        [500, 'unknown'],
        [404, 'refused'],
        [403, 'refused'],
    ] as const)(
        'is not done when somebody else saved first and the page does not open again (%s)',
        async (status, words) => {
            await typed({ status, how: { staleOn: '/app/a-form/anew' } });
            failsAfterStale = true;
            await press('Send');
            await expect.poll(text).toContain(say(words));
            nothingHappened();
        },
    );

    it('that gets something else than a page is not done', async () => {
        await typed({ status: 200, how: { body: '<h1>Welcome</h1>' } });
        await press('Send');
        await expect.poll(text).toContain(say('unknown'));
        expect(text()).not.toContain('Welcome');
        nothingHappened();
    });

    it('that is over a limit keeps the words of the limit, and only them', async () => {
        await typed({
            status: 429,
            how: {
                status: 429,
                type: 'application/problem+json',
                body: JSON.stringify({ title: 'Try again in 12 minutes.' }),
            },
        });
        await press('Send');
        await expect.poll(text).toContain('Try again in 12 minutes.');
        expect(toasts()).toHaveLength(1);
        nothingHappened();
    });

    it('whose page speaks for itself has only the words of its page', async () => {
        const heard: number[] = [];
        own = (status) => {
            heard.push(status);

            return false;
        };
        await typed({ status: 500 });
        await press('Send');
        await expect.poll(() => heard).toEqual([500]);
        expect(toasts()).toEqual([]);
        nothingHappened();
    });

    it('that works says so, also after one that failed', async () => {
        await typed({ status: 500 });
        await press('Send');
        await expect.poll(text).toContain(say('unknown'));
        failure = null;
        await press('Send');
        await expect.poll(text).toContain('It worked');
        await expect.poll(() => toasts().length).toBe(0);
    });
});

describe('a page that is only asked for', () => {
    it.each([403, 404, 500, 503])(
        'is the error page for %i',
        async (status) => {
            await typed({ status });
            await press('Open');
            await expect
                .poll(text)
                .toContain(w('en', `feedback.error_page.${status}.title`));
            expect(toasts()).toEqual([]);
            failure = null;
        },
    );

    it.each([502, 504])(
        'says in words that it did not come for %i',
        async (status) => {
            await typed({ status });
            await press('Open');
            await expect.poll(text).toContain(say('not_opened'));
            nothingHappened();
        },
    );

    it('says in words that it did not come when the line is dead', async () => {
        await typed({
            status: 0,
            how: { after: Promise.resolve('dies') },
        });
        await press('Open');
        await expect.poll(text).toContain(say('not_opened'));
        expect(toasts()).toHaveLength(1);
        nothingHappened();
    });

    it.each([403, 500])(
        'says it in words when it is a part of the page and fails with %i',
        async (status) => {
            await typed({ status });
            await press('Rows');
            await expect.poll(text).toContain(say('not_opened'));
            nothingHappened();
        },
    );
});
