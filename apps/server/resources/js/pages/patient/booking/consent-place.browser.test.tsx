// Where a person stands when they press "Pay" without the yes, and after they gave it (WALK-W12A, finding 11). The reason is on
// the screen where the page brings them, and "Consent given" does not hide behind the bar on top. The real client of Inertia,
// only the server is played.
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { consentStep, stepsPage } from '@/kit/booking/test-fixtures';
import { w } from '@/kit/test/lang-words';
import { playServer } from '@/kit/test/played-server';
import { drawn, openPage, serverPage, startApp } from '@/kit/test/real-app';
import type { Locale } from '@/types/ui-kit';
import BookingSteps from './steps';

vi.unmock('@inertiajs/react');

const BOOKING = '/app/people/p1/bookings/b1';
const startUrl = window.location.href;
const steps = {
    ...stepsPage,
    consent: {
        ...consentStep,
        text: {
            ...consentStep.text!,
            body: Array.from({ length: 10 }, () => consentStep.text!.body).join(
                '\n\n',
            ),
        },
    },
};
const given = {
    ...steps,
    consent: { state: 'given' as const, text: null, giveUrl: null },
};

const looks: { width: number; locale: Locale; largeText: boolean }[] = [
    { width: 360, locale: 'bn', largeText: false },
    { width: 360, locale: 'bn', largeText: true },
    { width: 1280, locale: 'en', largeText: false },
];

/** All of it stands on the screen, and nothing of it under the bar on top. */
function onScreen(words: string): boolean {
    const box = [...document.querySelectorAll('main *')]
        .findLast((one) => one.textContent?.includes(words))
        ?.getBoundingClientRect();
    const bar = document.querySelector('header')!.getBoundingClientRect();

    return (
        box !== undefined &&
        box.height > 0 &&
        box.top >= bar.bottom - 1 &&
        box.bottom <= window.innerHeight
    );
}

async function press(role: 'button' | 'checkbox', name: string) {
    const element = browser.getByRole(role, { name }).element();
    element.scrollIntoView({ block: 'center' });
    await drawn();
    await userEvent.click(element);
}

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', startUrl);
});

it('shows why nothing was paid, and then that the consent was given', async () => {
    let look = looks[0];
    let isGiven = false;
    playServer(({ path }) => {
        isGiven ||= path === steps.consent.giveUrl;

        return {
            page: serverPage(
                'patient/booking/steps',
                BOOKING,
                isGiven ? given : steps,
                look,
            ),
        };
    });
    await browser.viewport(look.width, 740);
    await startApp(
        { 'patient/booking/steps': BookingSteps },
        serverPage('patient/booking/steps', BOOKING, steps, look),
    );

    for (look of looks) {
        const { width, locale } = look;
        const where = `${width} px, ${locale}, large text ${look.largeText}`;
        isGiven = false;
        await browser.viewport(width, 740);
        await openPage(BOOKING);

        await press('button', w(locale, 'booking_steps.pay.practice_paid'));
        await drawn();
        expect(
            onScreen(w(locale, 'booking_steps.pay.consent_first')),
            where,
        ).toBe(true);

        await press('checkbox', w(locale, 'booking_steps.consent.tick'));
        await press('button', w(locale, 'booking_steps.consent.give'));
        await expect
            .poll(() =>
                document
                    .querySelector('main')
                    ?.textContent?.includes(
                        w(locale, 'booking_steps.consent.given'),
                    ),
            )
            .toBe(true);
        await drawn();
        expect(onScreen(w(locale, 'booking_steps.consent.given')), where).toBe(
            true,
        );
        expect(document.activeElement?.textContent, where).toContain(
            w(locale, 'booking_steps.consent.given'),
        );
        expect(document.activeElement, where).not.toBe(document.body);
    }
});
