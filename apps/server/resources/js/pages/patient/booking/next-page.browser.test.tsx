// Where the next page of a booking opens (WALK-W12A, finding 1). A send keeps the place on the page, so that the answer is seen
// beside its button. When the answer is ANOTHER page, that page opens at its top with the focus on its heading: whoever ticked
// a danger sign sees "Call 999" first, not the list of helplines under it. The real client of Inertia, only the server is played.
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { consentStep, stepsPage } from '@/kit/booking/test-fixtures';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import { drawn, openPage, serverPage, startApp } from '@/kit/test/real-app';
import type {
    BookingEmergencyPage,
    BookingStartPage,
    BookingTimesPage,
} from '@/types/booking-pages';
import type { Locale } from '@/types/ui-kit';
import BookingEmergency from './emergency';
import { show } from './mine-fixtures';
import BookingShow from './show';
import BookingStart from './start';
import BookingSteps from './steps';
import BookingTimes from './times';

vi.unmock('@inertiajs/react');

const PERSON = '/app/people/p1';
const START = `${PERSON}/book`;
const EMERGENCY = `${PERSON}/emergency`;
const TIMES = `${PERSON}/book/doctors/d1`;
const BOOKING = `${PERSON}/bookings/b1`;
const PAID = `${PERSON}/bookings/b2`;
const barName = 'আলহাজ্ব মোহাম্মদ ফরিদ উদ্দিন আহমেদ চৌধুরী';
const startUrl = window.location.href;

const help: BookingStartPage['help'] = {
    number: '999',
    helplines: ['999', '16263', '10921', '333'].map((number) => ({
        id: number,
        nameBn: 'জাতীয় জরুরি সেবা: অ্যাম্বুলেন্স, পুলিশ, ফায়ার সার্ভিস',
        nameEn: 'National emergency service: ambulance, police, fire service',
        number,
        available: null,
    })),
    hospitals: [],
};
const start: BookingStartPage = {
    barName,
    bookingOpen: true,
    coverage: 'covered',
    outsideText: null,
    profileUrl: PERSON,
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
    checkUrl: `${PERSON}/danger-checks`,
    nextUrl: null,
    doctorId: null,
    emergencyUrl: EMERGENCY,
    help,
};
const emergency: BookingEmergencyPage = {
    barName,
    help,
    place: null,
    areasUrl: '/areas',
    leftUrl: `${PERSON}/danger-checks/c1/left`,
    homeUrl: '/app',
};
const times: BookingTimesPage = {
    barName,
    doctor: {
        id: 'd1',
        name: 'সাদিয়া ইসলাম চৌধুরী',
        title: 'অধ্যাপক ডা.',
        photoUrl: null,
        photoSmallUrl: null,
        specialities: ['মেডিসিন'],
        qualificationLine: 'MBBS, FCPS (Medicine)',
        bmdcNumber: 'A-00001',
        languages: ['bn', 'en'],
        feeFromTaka: 1500,
        nextFreeAt: '2027-01-16T10:30:00Z',
        isSample: true,
    },
    day: '2027-01-16',
    days: Array.from({ length: 14 }, (_all, index) => ({
        day: `2027-01-${15 + index}`,
        free: 3,
    })),
    times: Array.from({ length: 7 }, (_all, index) => ({
        id: `t${index}`,
        startsAt: `2027-01-16T${10 + index}:30:00Z`,
        endsAt: `2027-01-16T${10 + index}:45:00Z`,
        modes: ['video' as const],
        prices: { video: 1500, audio: null },
    })),
    holdMinutes: 10,
    bookUrl: `${PERSON}/bookings`,
    dangerCheckId: 'c1',
    bookingsUrl: '/app/people/p2/bookings',
    startUrl: START,
    doctorsUrl: `${PERSON}/book/doctors`,
    emergencyUrl: EMERGENCY,
};
const steps = {
    ...stepsPage,
    barName,
    consent: { ...consentStep, state: 'given' as const, giveUrl: null },
};

const pages: Record<string, unknown> = {
    'patient/booking/start': BookingStart,
    'patient/booking/emergency': BookingEmergency,
    'patient/booking/times': BookingTimes,
    'patient/booking/steps': BookingSteps,
    'patient/booking/show': BookingShow,
};

const looks: { width: number; locale: Locale; largeText: boolean }[] = [
    { width: 360, locale: 'bn', largeText: false },
    { width: 360, locale: 'bn', largeText: true },
    { width: 360, locale: 'en', largeText: true },
    { width: 1280, locale: 'bn', largeText: false },
    { width: 1280, locale: 'en', largeText: true },
];

/** All of it stands on the screen, and under the fixed top bar nothing is hidden. */
function onScreen(element: Element | null | undefined): boolean {
    const box = element?.getBoundingClientRect();
    const bar = document.querySelector('header')!.getBoundingClientRect();

    return (
        box !== undefined &&
        box.height > 0 &&
        box.top >= bar.bottom - 1 &&
        box.bottom <= window.innerHeight
    );
}

/** The smallest element that says it. */
const seen = (words: string) =>
    [...document.querySelectorAll('main *')].findLast((one) =>
        one.textContent?.includes(words),
    );

const button = (name: string) => browser.getByRole('button', { name });

/** The person has scrolled down to the button, as on a small phone. */
async function press(name: string) {
    const element = button(name).element();
    element.scrollIntoView({ block: 'center' });
    await drawn();
    await userEvent.click(element);
}

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('opens another page at its top with the focus on its heading, and keeps the place on the same page', async () => {
    let look = looks[0];
    let paid = true;
    /** The answer to the payment is a failure, although it was paid. */
    let isLost = false;
    const at = (component: string, url: string, props: object) => ({
        page: serverPage(component, url, props, look),
    });
    playServer(({ method, path }) => {
        if (path === `${BOOKING}/pay`) {
            return isLost
                ? { status: 500, body: '<h1>Server Error</h1>' }
                : paid
                  ? at('patient/booking/show', PAID, { ...show, barName })
                  : at('patient/booking/steps', BOOKING, {
                        ...steps,
                        errors: { form: 'The payment failed.' },
                    });
        }
        if (path === START) {
            return at('patient/booking/start', START, start);
        }
        if (path === TIMES) {
            return at('patient/booking/times', TIMES, times);
        }

        // The address of the booking shows the consult once it is paid.
        if (path === BOOKING && isLost) {
            return at('patient/booking/show', BOOKING, { ...show, barName });
        }

        return method === 'POST' && path === start.checkUrl
            ? at('patient/booking/emergency', EMERGENCY, emergency)
            : at('patient/booking/steps', BOOKING, steps);
    });
    await browser.viewport(look.width, 740);
    await startApp(
        pages,
        serverPage('patient/booking/start', START, start, look),
    );

    for (look of looks) {
        const { width, locale } = look;
        const where = `${width} px, ${locale}, large text ${look.largeText}`;
        await browser.viewport(width, width === 360 ? 740 : 900);

        // A danger sign: 999 before everything else.
        await openPage(START);
        await userEvent.click(browser.getByRole('checkbox').last());
        await press(w(locale, 'booking_find.start.some'));
        await expect
            .poll(() => window.location.pathname, { message: where })
            .toBe(EMERGENCY);
        await drawn();
        expect(window.scrollY, where).toBe(0);
        expect(document.activeElement?.tagName, where).toBe('H1');
        expect(
            onScreen(seen(w(locale, 'feedback.emergency.title'))),
            where,
        ).toBe(true);
        expect(
            onScreen(document.querySelector('main a[href="tel:999"]')),
            where,
        ).toBe(true);

        // A time: whose it is, when, and that it is held.
        await openPage(TIMES);
        await userEvent.click(
            browser.getByRole('button', { name: /[5৫]:[3৩][0০]/ }),
        );
        await press(w(locale, 'booking_find.times.book'));
        await expect
            .poll(() => window.location.pathname, { message: where })
            .toBe(BOOKING);
        await drawn();
        expect(window.scrollY, where).toBe(0);
        expect(document.activeElement?.tagName, where).toBe('H1');
        expect(
            onScreen(seen(w(locale, 'booking_steps.held.title'))),
            where,
        ).toBe(true);

        // The payment failed: the same page, so the words stand where the person pressed.
        paid = false;
        await press(w(locale, 'booking_steps.pay.practice_failed'));
        await expect.poll(() => seen('The payment failed.')).toBeDefined();
        await drawn();
        expect(window.scrollY, where).toBeGreaterThan(100);
        expect(onScreen(seen('The payment failed.')), where).toBe(true);

        // It worked: "confirmed", the doctor and the time.
        paid = true;
        await press(w(locale, 'booking_steps.pay.practice_paid'));
        await expect
            .poll(() => window.location.pathname, { message: where })
            .toBe(PAID);
        await drawn();
        expect(window.scrollY, where).toBe(0);
        expect(document.activeElement?.tagName, where).toBe('H1');
        expect(
            onScreen(seen(w(locale, 'booking.status.confirmed'))),
            where,
        ).toBe(true);
        expect(
            onScreen(
                [...document.querySelectorAll('main h2')].find((one) =>
                    one.textContent?.includes(show.booking.doctor.name!),
                ),
            ),
            where,
        ).toBe(true);
        expect(
            onScreen(
                [...document.querySelectorAll('main dd')].find((one) =>
                    /2027|২০২৭/.test(one.textContent ?? ''),
                ),
            ),
            where,
        ).toBe(true);

        // The answer got lost, and "Look" finds it paid (WALK-W12A-3, 3): the same page, at its top as well.
        await openPage(BOOKING);
        isLost = true;
        await press(w(locale, 'booking_steps.pay.practice_paid'));
        await expect
            .poll(() => seen(w(locale, 'booking_steps.failed.payment')))
            .toBeDefined();
        await press(w(locale, 'booking_steps.failed.look'));
        await expect
            .poll(() => seen(w(locale, 'booking.status.confirmed')), {
                message: where,
            })
            .toBeDefined();
        await drawn();
        isLost = false;
        expect(window.scrollY, where).toBe(0);
        expect(document.activeElement?.tagName, where).toBe('H1');
        expect(
            onScreen(seen(w(locale, 'booking.status.confirmed'))),
            where,
        ).toBe(true);
    }
});
