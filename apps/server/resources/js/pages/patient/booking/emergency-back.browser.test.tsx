// A phone that a family shares. Somebody read a page of a patient, then the emergency page, and the session
// ended. "Another place" keeps the numbers on the page, so the sign-in page, which tells the browser to forget
// the earlier pages, is never shown. The Back button must still show nothing of them. Only a real browser
// with the real Inertia client can prove it: its history, its encryption, a real step back. Only the server
// is played: it answers what IdleTimeout and SignInController answer.
import { createInertiaApp, router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { TooltipProvider } from '@/components/ui/tooltip';
import { areaOfThisTest } from '@/kit/test/area-words';
import { w } from '@/kit/test/lang-words';
import { KitRoot, preloadMessages } from '@/kit/theme/kit-root';
import type { BookingEmergencyPage } from '@/types/booking-pages';
import BookingEmergency from './emergency';

vi.unmock('@inertiajs/react');

const SECRET = 'Rahima Khatun, penicillin';
const PATIENT = '/app/people/p1/health';
const EMERGENCY = '/app/people/p1/emergency';
const startUrl = window.location.href;
const drawn: string[] = [];

const emergency: BookingEmergencyPage = {
    barName: null,
    help: {
        number: '999',
        helplines: [
            {
                id: 'h1',
                nameBn: 'স্বাস্থ্য বাতায়ন',
                nameEn: 'Health line',
                number: '16263',
                available: null,
            },
        ],
        hospitals: [
            {
                id: 'o1',
                nameBn: 'বরগুনা হাসপাতাল',
                nameEn: 'Barguna Hospital',
                kind: 'government',
                phone: '+8801712345678',
                address: null,
                hasEmergency: true,
                lat: null,
                lng: null,
            },
        ],
    },
    place: { id: 'u1', nameBn: 'বরগুনা সদর', nameEn: 'Barguna Sadar' },
    areasUrl: '/api/v1/emergency-help/areas',
    leftUrl: null,
    doctorNowUrl: null,
    homeUrl: '/app',
};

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
    'patient/booking/emergency': BookingEmergency,
    'patient/auth/sign-in': SignInPage,
};

function pageOf(
    component: string,
    url: string,
    props: object = {},
    clearHistory = false,
) {
    return {
        component,
        url,
        version: null,
        encryptHistory: true,
        clearHistory,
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
    vi.restoreAllMocks();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('shows nothing of the patient on a step back after the session has ended under the numbers', async () => {
    await browser.viewport(360, 800);
    await preloadMessages('en', areaOfThisTest());
    vi.spyOn(window, 'fetch').mockImplementation(async () =>
        Response.json({
            data: [
                {
                    id: 'd1',
                    name_bn: 'বরগুনা',
                    name_en: 'Barguna',
                    upazilas: [
                        { id: 'u2', name_bn: 'আমতলী', name_en: 'Amtali' },
                    ],
                },
            ],
        }),
    );
    let ended = false;
    const asked: string[] = [];
    const { http } = await import('@inertiajs/react');
    const request = async (config: { url: string }) => {
        const { pathname } = new URL(config.url, window.location.origin);
        asked.push(pathname);
        const page = ended
            ? pageOf('patient/auth/sign-in', '/app/sign-in', {}, true)
            : pathname === PATIENT
              ? pageOf('patient/health', PATIENT, { about: SECRET })
              : pageOf('patient/booking/emergency', EMERGENCY, emergency);

        return http.processResponse({
            status: 200,
            headers: { 'x-inertia': 'true' },
            data: JSON.stringify(page),
        });
    };
    const mount = document.createElement('div');
    mount.id = 'app';
    document.body.append(mount);
    window.history.replaceState(null, '', PATIENT);
    await createInertiaApp({
        page: pageOf('patient/health', PATIENT, { about: SECRET }) as never,
        resolve: (name) => pages[name] as never,
        layout: () => KitRoot,
        progress: false,
        http: { request } as never,
        setup: ({ App, props }) => {
            render(
                <TooltipProvider delayDuration={0}>
                    <App {...props} />
                </TooltipProvider>,
                { container: mount },
            );
        },
    });
    const other = () =>
        screen.findByRole('button', {
            name: w('en', 'booking_find.emergency.other_place'),
        });

    expect(await screen.findByText(SECRET)).toBeVisible();
    router.visit(EMERGENCY);
    await other();

    // While the session lives, a step back shows the page from the history, without the server. This is
    // what must not happen after the end, and it shows that this test would see it.
    const before = asked.length;
    window.history.back();
    expect(await screen.findByText(SECRET)).toBeVisible();
    window.history.forward();
    await userEvent.click(await other());
    expect(asked).toHaveLength(before);

    ended = true;
    await userEvent.selectOptions(
        await screen.findByLabelText(
            w('en', 'booking_find.emergency.district'),
        ),
        'd1',
    );
    await userEvent.selectOptions(
        screen.getByLabelText(w('en', 'booking_find.emergency.upazila')),
        'u2',
    );
    await userEvent.click(
        screen.getByRole('button', {
            name: w('en', 'booking_find.emergency.show'),
        }),
    );
    expect(
        await screen.findByText(w('en', 'booking_find.emergency.session_over')),
    ).toBeVisible();
    for (const number of ['tel:999', 'tel:16263', 'tel:+8801712345678']) {
        expect(
            document.querySelector(`main a[href="${number}"]`),
        ).toBeVisible();
    }

    drawn.length = 0;
    asked.length = 0;
    window.history.back();

    expect(await screen.findByText('The sign-in page')).toBeVisible();
    // Every drawing of a page is noted: not even for a moment.
    expect(drawn).not.toContain('patient');
    expect(asked).toEqual([PATIENT]);
    expect(document.body.textContent).not.toContain(SECRET);

    // And a step forward: the emergency page of that person asks the server as well.
    drawn.length = 0;
    window.history.forward();
    await expect.poll(() => asked).toHaveLength(2);
    expect(drawn).not.toContain('patient');
});
