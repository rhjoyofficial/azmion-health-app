// The page after a time was picked, in a real browser: it fits a 360 px phone in Bangla with large text, passes every rule of axe in
// Light and Night, and everything to press is at least 44 px high (WCAG 2.2, spec/06).
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import {
    consentStep,
    intakeStep,
    stepsPage,
    voiceStep,
} from '@/kit/booking/test-fixtures';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import type { BookingStepsPage } from '@/types/booking-pages';
import BookingSteps from './steps';

const signedInProps = {
    auth: { user: { id: 'u1', name: 'Rahima' }, permissions: [] },
};
const NAME = 'নুসরাত জাহান তাসনিম মীম';
const WORDS = 'তিনদিনধরেজ্বরআরকাশিরাতেঘুমহয়না'.repeat(3);

const full: BookingStepsPage = {
    ...stepsPage,
    barName: NAME,
    readers: {
        names: [NAME, 'Mohammad Abdul Karim Chowdhury'],
        personName: NAME,
    },
    intake: {
        ...intakeStep,
        version: 'v-1',
        answers: [{ question: 'problem', answer: WORDS }],
        earlier: null,
    },
    voice: {
        ...voiceStep,
        note: { url: '/x', seconds: 65, recordedAt: stepsPage.serverNow },
        removeUrl: '/x',
    },
};

const cases: { name: string; props: BookingStepsPage }[] = [
    { name: 'fresh', props: stepsPage },
    { name: 'filled, for somebody else', props: full },
    {
        name: 'with the words of an earlier booking',
        props: {
            ...stepsPage,
            intake: {
                ...intakeStep,
                earlier: {
                    answers: [{ question: 'problem', answer: WORDS }],
                    writtenAt: stepsPage.serverNow,
                },
            },
        },
    },
    {
        name: 'the form closed, the yes given, not allowed to pay',
        props: {
            ...full,
            intake: null,
            voice: null,
            formClosed: 'এই ফর্মের জন্য নতুন সম্মতি লাগবে।',
            consent: { ...consentStep, state: 'given', giveUrl: null },
            pay: { kind: 'redirect', url: null },
        },
    },
    {
        name: 'the time is over',
        props: { ...full, payBy: stepsPage.serverNow },
    },
];

describe('the steps after a time was picked', () => {
    it.each(cases)(
        '$name: fits 360 px in Bangla with large text, in Night, with every rule of axe',
        async ({ props }) => {
            await page.viewport(360, 800);
            await renderKitPage(<BookingSteps {...props} />, {
                locale: 'bn',
                largeText: true,
                theme: 'dark',
                props: signedInProps,
            });
            await expect
                .poll(() => getComputedStyle(document.documentElement).fontSize)
                .toBe('20.8px');
            expectFits(360);
            await expectNoAxeViolationsAll();
        },
    );

    it.each([360, 1440])(
        'fits %i px in English, in Light, with every rule of axe',
        async (width) => {
            await page.viewport(width, 900);
            await renderKitPage(<BookingSteps {...full} />, {
                props: signedInProps,
            });
            expectFits(width);
            await expectNoAxeViolationsAll();
        },
    );

    // WALK-W12A, finding 5: whoever says yes has seen the whole text, so it never stands in a box of its own that scrolls.
    it.each([
        [360, true],
        [360, false],
        [768, false],
        [1280, true],
        [1280, false],
    ] as const)(
        'shows the whole text of the consent at %i px, large text: %s',
        async (width, largeText) => {
            const paragraph =
                'ডাক্তার আপনাকে দূর থেকে দেখবেন বা শুনবেন। হাতে ধরে পরীক্ষা করতে পারবেন না।';
            const body = [
                ...Array.from({ length: 12 }, () => paragraph),
                'শেষ কথা',
            ].join('\n\n');

            await page.viewport(width, 740);
            await renderKitPage(
                <BookingSteps
                    {...stepsPage}
                    consent={{
                        ...consentStep,
                        text: { ...consentStep.text!, locale: 'bn', body },
                    }}
                />,
                { locale: 'bn', largeText, props: signedInProps },
            );

            const text = [
                ...document.querySelectorAll<HTMLElement>('main form *'),
            ].find((one) => one.textContent === body)!;

            expect(text.scrollHeight).toBeLessThanOrEqual(
                text.clientHeight + 1,
            );
            expect(text.clientHeight).toBeGreaterThan(400);
            expect(text.tabIndex).toBe(-1);
            expectFits(width);
        },
    );

    it('gives a finger 44 px everywhere', async () => {
        await page.viewport(360, 800);
        await renderKitPage(<BookingSteps {...full} />, {
            props: signedInProps,
        });

        const small = [
            ...document.querySelectorAll<HTMLElement>(
                'main button, main a[href], main textarea, main label:has(input)',
            ),
        ]
            .filter((one) => one.getClientRects().length > 0)
            // The dot of a radio and the box of a tick are small; the kit gives their row the height, and the words press them too.
            .map((one) =>
                one.matches('[role=radio], [role=checkbox]')
                    ? (one.parentElement ?? one)
                    : one,
            )
            .filter((one) => one.getBoundingClientRect().height < 44)
            .map((one) => one.textContent);

        expect(small).toEqual([]);
    });
});
