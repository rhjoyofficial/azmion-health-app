// The four pages before a booking in a real browser, as an old person on a small cheap phone sees them:
// 360 px wide, Bangla, large text, long names. Nothing reaches past the right edge, everything that can
// be pressed is 44 px high, 999 is on the first screen, and axe runs with the real colours by day and
// at night. Each look leaves a picture in node_modules/.cache/dorodi-evidence.
import type { ReactElement } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import type { Theme } from '@/kit/test/browser-pages';
import {
    expectNoAxeViolationsAll,
    kitCommands,
} from '@/kit/test/browser-setup';
import { pastTheEdge } from '@/kit/test/browser-shots';
import type {
    BookingDoctorsPage,
    BookingEmergencyPage,
    BookingStartPage,
    BookingTimesPage,
} from '@/types/booking-pages';
import type { Locale } from '@/types/ui-kit';
import BookingDoctors from './doctors';
import BookingEmergency from './emergency';
import BookingStart from './start';
import BookingTimes from './times';
import PatientSignIn from '../auth/sign-in';

const barName = 'আলহাজ্ব মোহাম্মদ ফরিদ উদ্দিন আহমেদ চৌধুরী';
const help: BookingStartPage['help'] = {
    number: '999',
    helplines: [
        {
            id: 'h1',
            nameBn: 'জাতীয় জরুরি সেবা: অ্যাম্বুলেন্স, পুলিশ, ফায়ার সার্ভিস',
            nameEn: 'National emergency service: ambulance, police, fire service',
            number: '999',
            available: '২৪ ঘণ্টা',
        },
        {
            id: 'h2',
            nameBn: 'স্বাস্থ্য বাতায়ন',
            nameEn: 'Shastho Batayon health line',
            number: '16263',
            available: null,
        },
    ],
    hospitals: [
        {
            id: 'o1',
            nameBn: 'বরগুনা জেনারেল হাসপাতাল',
            nameEn: 'Barguna General Hospital',
            kind: 'government',
            phone: '+8801712345678',
            address: 'হাসপাতাল সড়ক, বরগুনা সদর',
            hasEmergency: true,
            lat: '22.15',
            lng: '90.11',
        },
        {
            id: 'o2',
            nameBn: 'আমতলী উপজেলা স্বাস্থ্য কমপ্লেক্স',
            nameEn: 'Amtali Upazila Health Complex',
            kind: 'government',
            phone: null,
            address: null,
            hasEmergency: false,
            lat: null,
            lng: null,
        },
    ],
};
const doctor: BookingTimesPage['doctor'] = {
    id: 'd1',
    name: 'সাদিয়া ইসলাম চৌধুরী (নমুনা)',
    title: 'অধ্যাপক ডা.',
    photoUrl: null,
    photoSmallUrl: null,
    specialities: ['মেডিসিন', 'স্ত্রীরোগ ও প্রসূতিবিদ্যা'],
    qualificationLine: 'MBBS, FCPS (Medicine), MD (Internal Medicine)',
    bmdcNumber: 'A-00001',
    languages: ['bn', 'en'],
    feeFromTaka: 1500,
    nextFreeAt: '2027-01-16T10:30:00Z',
    isSample: true,
};
const start: BookingStartPage = {
    barName,
    bookingOpen: true,
    coverage: 'covered',
    outsideText: null,
    profileUrl: '/app/people/p1',
    consentUrl: null,
    consentWaits: null,
    dangerList: {
        version: 'v1',
        signs: [
            ['বুকে ব্যথা বা চাপ লাগছে', 'Chest pain or pressure'],
            ['শ্বাস নিতে খুব কষ্ট হচ্ছে', 'Very hard to breathe'],
            ['অজ্ঞান হয়ে গেছেন বা খিঁচুনি হচ্ছে', 'Fainted or has a fit'],
            ['অনেক রক্তপাত থামছে না', 'Heavy bleeding that does not stop'],
            [
                'শরীরের এক পাশ হঠাৎ অবশ, মুখ বেঁকে গেছে, কথা জড়িয়ে যাচ্ছে',
                'One side of the body suddenly weak, face bent, speech unclear',
            ],
        ].map(([labelBn, labelEn], index) => ({
            id: `s${index}`,
            labelBn,
            labelEn,
        })),
    },
    clearUntil: null,
    checkUrl: '/check',
    nextUrl: '/next',
    doctorId: null,
    to: null,
    emergencyUrl: '/emergency',
    help,
};
const emergency: BookingEmergencyPage = {
    barName,
    help,
    place: { id: 'u1', nameBn: 'বরগুনা সদর', nameEn: 'Barguna Sadar' },
    areasUrl: '/areas',
    leftUrl: '/left',
    doctorNowUrl: null,
    homeUrl: '/app',
};
const doctors: BookingDoctorsPage = {
    barName,
    doctors: {
        data: [1, 2].map((one) => ({
            doctor: { ...doctor, id: `d${one}` },
            timesUrl: `/times/${one}`,
        })),
        meta: { limit: 20, has_more: true, next_cursor: 'x' },
        links: { next: '/more' },
    },
    specialities: [
        { slug: 'a', name: 'মেডিসিন' },
        { slug: 'b', name: 'স্ত্রীরোগ ও প্রসূতিবিদ্যা' },
        { slug: 'c', name: 'শিশু' },
    ],
    bookingOpen: true,
    referral: null,
    checkUrl: '/start',
    emergencyUrl: '/emergency',
};
const times: BookingTimesPage = {
    barName,
    doctor,
    day: '2027-01-16',
    days: Array.from({ length: 14 }, (_all, index) => ({
        day: `2027-01-${15 + index}`,
        free: index % 3,
    })),
    times: Array.from({ length: 7 }, (_all, index) => ({
        id: `t${index}`,
        startsAt: `2027-01-16T${10 + index}:30:00Z`,
        endsAt: `2027-01-16T${10 + index}:45:00Z`,
        modes: ['video' as const, 'audio' as const],
        prices: { video: 1500, audio: 1200 },
    })),
    holdMinutes: 10,
    ownDoctor: null,
    referral: null,
    bookUrl: '/book',
    dangerCheckId: 'c1',
    bookingsUrl: '/app/people/p2/bookings',
    startUrl: '/start',
    doctorsUrl: '/doctors',
    emergencyUrl: '/emergency',
};

const tickFirst = async () => {
    await userEvent.click(page.getByRole('checkbox').first());
};
const pickTime = async () => {
    await userEvent.click(page.getByRole('button', { name: /[5৫]:[3৩][0০]/ }));
};

const looks: {
    name: string;
    element: () => ReactElement;
    act?: () => Promise<void>;
    /** 999 stands on the first screen of a small phone. */
    helpFirst: boolean;
}[] = [
    {
        name: 'start',
        element: () => <BookingStart {...start} />,
        helpFirst: true,
    },
    {
        name: 'start-ticked',
        element: () => <BookingStart {...start} />,
        act: tickFirst,
        helpFirst: true,
    },
    {
        name: 'start-in-the-way',
        element: () => (
            <BookingStart
                {...start}
                bookingOpen={false}
                coverage="not_covered"
                outsideText="আমরা এখন শুধু বরগুনা জেলায় সেবা দিই। আপনার এলাকায় চালু হলে জানাব।"
                consentUrl="/terms"
                clearUntil="2027-01-15T08:30:00Z"
            />
        ),
        helpFirst: true,
    },
    {
        name: 'emergency',
        element: () => <BookingEmergency {...emergency} />,
        helpFirst: true,
    },
    {
        name: 'doctors',
        element: () => <BookingDoctors {...doctors} />,
        helpFirst: true,
    },
    {
        name: 'times',
        element: () => <BookingTimes {...times} />,
        act: pickTime,
        helpFirst: true,
    },
];

const views: {
    width: number;
    locale: Locale;
    theme: Theme;
    largeText: boolean;
}[] = [
    { width: 360, locale: 'bn', theme: 'light', largeText: true },
    { width: 360, locale: 'en', theme: 'dark', largeText: true },
    { width: 1440, locale: 'bn', theme: 'dark', largeText: false },
    { width: 1440, locale: 'en', theme: 'light', largeText: false },
];

/** What can be pressed in the page itself and is lower than 44 px (0.5 px of rounding is let through). */
function tooLow(): string[] {
    return [
        ...document.querySelectorAll<HTMLElement>('main a[href], main button'),
    ]
        .filter(
            (one) =>
                one.getBoundingClientRect().height > 0 &&
                // The small square of a checkbox and a radio: its whole row is the target.
                !['checkbox', 'radio'].includes(one.getAttribute('role') ?? ''),
        )
        .filter((one) => one.getBoundingClientRect().height < 43.5)
        .map(
            (one) =>
                `${one.textContent?.slice(0, 30)} ${Math.round(one.getBoundingClientRect().height)}`,
        );
}

/** Buttons and links whose words spill over their own edge: on the small phone they are cut or unreadable. */
function spilling(): string[] {
    return [
        ...document.querySelectorAll<HTMLElement>('main a[href], main button'),
    ]
        .filter(
            (one) => one.clientWidth > 0 && one.scrollWidth > one.clientWidth,
        )
        .map((one) => `${one.textContent?.slice(0, 40)}`);
}

describe.each(views)(
    '$width px, $locale, $theme, large text $largeText',
    ({ width, locale, theme, largeText }) => {
        it.each(looks)('$name', async ({ name, element, act, helpFirst }) => {
            await page.viewport(width, 800);
            await renderKitPage(element(), {
                locale,
                theme,
                largeText,
                url: '/app/people/p1/book',
                props: { auth: { user: { id: 'u1', name: 'রহিমা খাতুন' } } },
            });
            await act?.();

            expect(pastTheEdge()).toEqual([]);
            expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(
                width,
            );
            expect(tooLow()).toEqual([]);
            expect(spilling()).toEqual([]);

            if (helpFirst) {
                window.scrollTo(0, 0);
                const call = [
                    ...document.querySelectorAll<HTMLElement>(
                        'main a[href="tel:999"]',
                    ),
                ].find((one) => one.getBoundingClientRect().height > 0);
                expect(call?.getBoundingClientRect().bottom).toBeLessThan(800);
            }

            await expectNoAxeViolationsAll();
            await page.viewport(
                width,
                Math.max(900, document.documentElement.scrollHeight),
            );
            const png = await page.screenshot({ base64: true, save: false });
            await kitCommands.writeEvidence(
                `w12a-a-${name}-${width}-${locale}-${theme}.png`,
                png,
                'base64',
            );
        });
    },
);

// Two places a tick can meet on its way: the window that says the session ends, and the sign-in page.
describe.each(views)(
    'a session that ends, $width px, $locale, $theme',
    ({ width, locale, theme, largeText }) => {
        const see = async (name: string, area: string) => {
            // The window opens after a little more than a second, longer than the usual wait.
            await vi.waitFor(
                () =>
                    expect(
                        document.querySelector(`${area} a[href="tel:999"]`),
                    ).not.toBeNull(),
                { timeout: 8000 },
            );
            const call = document.querySelector<HTMLElement>(
                `${area} a[href="tel:999"]`,
            )!;

            expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(
                width,
            );
            expect(call.getBoundingClientRect().bottom).toBeLessThan(800);
            expect(call.getBoundingClientRect().height).toBeGreaterThan(43);
            expect(call.scrollWidth).toBeLessThanOrEqual(call.clientWidth);
            await expectNoAxeViolationsAll();
            const png = await page.screenshot({ base64: true, save: false });
            await kitCommands.writeEvidence(
                `w12a-a-${name}-${width}-${locale}-${theme}.png`,
                png,
                'base64',
            );
        };

        it('999 can be pressed in the window over the start page', async () => {
            await page.viewport(width, 800);
            await renderKitPage(<BookingStart {...start} />, {
                locale,
                theme,
                largeText,
                url: '/app/people/p1/book',
                props: {
                    auth: { user: { id: 'u1', name: 'রহিমা খাতুন' } },
                    sessionTimeout: {
                        idleMinutes: 2.02,
                        warnBeforeSeconds: 120,
                        keepaliveUrl: '/session/keepalive',
                        signOutUrl: '/sign-out',
                    },
                },
            });
            await see('window', '[role="dialog"]');
        });

        it('999 stands on the first screen of the sign-in page', async () => {
            await page.viewport(width, 800);
            await renderKitPage(
                <PatientSignIn
                    surface="patient_web"
                    step="phone"
                    phoneMasked={null}
                    codeLength={6}
                    resendAfterSeconds={60}
                    codeValidMinutes={5}
                    problem={null}
                    devMessagesUrl={null}
                    accounts={null}
                    notice="signed_out_idle"
                    actions={{
                        sendCode: '/app/sign-in/code',
                        verifyCode: '/app/sign-in/verify',
                        changeNumber: '/app/sign-in/change',
                        chooseAccount: null,
                        forgotPin: '/app/pin/forgot',
                    }}
                />,
                { locale, theme, largeText, url: '/app/sign-in' },
            );
            await see('sign-in', 'main');
        });
    },
);
