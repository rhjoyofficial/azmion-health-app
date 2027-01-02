// A danger sign is ticked and no answer comes (WALK-W12A-3, finding 2). On a small phone the button stands far below the warning, so
// the page brings "Do not wait. Call 999 now" to the top of the screen itself, with the focus on it: in every way the answer can
// fail, and again when it fails again. The real client of Inertia, only the server is played.
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import type { PlayedAnswer } from '@/kit/test/played-server';
import { drawn, openPage, serverPage, startApp } from '@/kit/test/real-app';
import type { BookingStartPage } from '@/types/booking-pages';
import type { Locale } from '@/types/ui-kit';
import BookingStart from './start';

vi.unmock('@inertiajs/react');

const HOME = '/app';
const START = '/app/people/p1/book';
const startUrl = window.location.href;
const start: BookingStartPage = {
    barName: 'আলহাজ্ব মোহাম্মদ ফরিদ উদ্দিন আহমেদ চৌধুরী',
    bookingOpen: true,
    coverage: 'covered',
    outsideText: null,
    profileUrl: '/app/people/p1',
    consentUrl: null,
    consentWaits: null,
    dangerList: {
        version: 'v1',
        signs: Array.from({ length: 9 }, (_all, index) => ({
            id: `s${index}`,
            labelBn: `বুকে ব্যথা বা চাপ লাগছে, বাম হাতে ছড়িয়ে যাচ্ছে ${index}`,
            labelEn: `Chest pain or pressure that goes into the left arm ${index}`,
        })),
    },
    clearUntil: null,
    checkUrl: '/app/people/p1/danger-checks',
    nextUrl: null,
    doctorId: null,
    to: null,
    emergencyUrl: '/app/people/p1/emergency',
    help: {
        number: '999',
        helplines: ['999', '16263'].map((number) => ({
            id: number,
            nameBn: 'জাতীয় জরুরি সেবা',
            nameEn: 'National emergency service',
            number,
            available: null,
        })),
        hospitals: [],
    },
};

const failures: [name: string, answer: PlayedAnswer, words: string][] = [
    ['our server', { status: 500 }, 'failed_ticked'],
    ['the server is away', { status: 503 }, 'failed_ticked'],
    ['the web server in front', { status: 502 }, 'failed_ticked'],
    ['too many tries', { status: 429 }, 'failed_ticked'],
    [
        'a dead line',
        { after: Promise.resolve<'dies'>('dies') },
        'failed_ticked',
    ],
];

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('brings "do not wait, call 999" to the top with the focus on it, however the answer fails', async () => {
    let look: { locale: Locale; largeText: boolean } = {
        locale: 'bn',
        largeText: false,
    };
    let answer: PlayedAnswer = {};
    let isChanged = false;
    playServer(({ method, path }) =>
        method === 'POST' && !isChanged
            ? answer
            : {
                  page:
                      path === HOME
                          ? serverPage('patient/home', HOME, {}, look)
                          : serverPage(
                                'patient/booking/start',
                                START,
                                {
                                    ...start,
                                    errors:
                                        method === 'POST'
                                            ? { dangerCheck: 'New questions.' }
                                            : {},
                                },
                                look,
                            ),
              },
    );
    await browser.viewport(360, 740);
    await startApp(
        {
            'patient/home': () => <h1>The home page</h1>,
            'patient/booking/start': BookingStart,
        },
        serverPage('patient/home', HOME),
    );
    const press = async (name: string) => {
        const button = browser.getByRole('button', { name }).element();
        button.scrollIntoView({ block: 'center' });
        await drawn();
        await userEvent.click(button);
    };
    const isAtTop = async (words: string, where: string) => {
        const says = w(look.locale, `booking_find.start.${words}`);
        await expect
            .poll(() => document.activeElement?.textContent, { message: where })
            .toContain(says);
        await drawn();
        const bar = document
            .querySelector('header')!
            .getBoundingClientRect().bottom;
        const box = document.activeElement!.getBoundingClientRect();
        const call = document
            .activeElement!.querySelector('a[href="tel:999"]')!
            .getBoundingClientRect();

        expect(document.activeElement, where).toHaveAttribute('role', 'alert');
        expect(box.top, where).toBeGreaterThanOrEqual(bar - 1);
        expect(box.top, where).toBeLessThan(bar + 40);
        expect(call.bottom, where).toBeLessThanOrEqual(window.innerHeight);
    };

    for (look of [
        { locale: 'bn', largeText: false },
        { locale: 'bn', largeText: true },
        { locale: 'en', largeText: false },
    ] as const) {
        for (const [name, fails, words] of failures) {
            const where = `${name}, ${look.locale}, large ${look.largeText}`;
            answer = fails;
            await openPage(HOME);
            await openPage(START);
            await userEvent.click(browser.getByRole('checkbox').last());
            // Twice: the second time the same words come again.
            for (let time = 0; time < 2; time++) {
                await press(w(look.locale, 'booking_find.start.some'));
                await isAtTop(words, `${where}, time ${time + 1}`);
            }
        }

        // The questions have changed meanwhile: nobody has judged the sign, so 999 stays on top as well.
        isChanged = true;
        await openPage(HOME);
        await openPage(START);
        await userEvent.click(browser.getByRole('checkbox').last());
        await press(w(look.locale, 'booking_find.start.some'));
        await isAtTop('stopped_title', 'the list changed');
        isChanged = false;
    }
});
