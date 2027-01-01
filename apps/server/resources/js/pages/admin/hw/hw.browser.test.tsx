// The two pages of the help of a health worker in the real browser (plan-WP-24, part 24c): each step on a phone of 360, also with text of 130 %,
// axe with the contrast rule on, targets of 44 px, and a picture of each to look at.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import AssistShow from '@/pages/patient/assist/show';
import HelpAPatient from './index';
import { form, steps } from './samples';

const props = {
    auth: { user: { id: 'u', name: 'Rina Helper' }, permissions: [] },
};
const long = 'Mosammat Rahima Khatun Chowdhury Bhuiyan';

const pages: Record<string, { node: ReactElement; url: string }> = {
    ...Object.fromEntries(
        Object.entries(steps).map(([name, state]) => [
            name.replaceAll(/[ ,]+/g, '-'),
            { node: <HelpAPatient {...state} form={form} />, url: '/hw' },
        ]),
    ),
    patient: {
        node: (
            <AssistShow
                helper={long}
                personName={long}
                startedAt="2027-01-15T06:00:00Z"
                endsAt="2027-01-15T10:00:00Z"
                isOpen
                endUrl="/app/people/p1/assist/s1/end"
            />
        ),
        url: '/app/people/p1/assist/s1',
    },
};

/** Buttons and links of the page itself that are lower than a finger; the box of a tick has its label as target. */
const tooSmall = () =>
    [
        ...document.querySelectorAll<HTMLElement>(
            'main button:not([role=checkbox], [role=radio]), main a[href]',
        ),
    ]
        .filter((one) => {
            const { width, height } = one.getBoundingClientRect();

            return width > 0 && height < 43.5;
        })
        .map((one) => `${one.tagName} "${one.textContent?.slice(0, 30)}"`);

describe.each(Object.entries(pages))('%s', (name, { node, url }) => {
    it.each(combinations)('$theme, $locale at 360', async (look) => {
        await page.viewport(360, 900);
        await renderKitPage(node, { ...look, url, props });

        expectFits(360);
        await expectNoAxeViolationsAll();
        await shoot(
            `W24c-${name}-360-${look.locale}-${look.theme}.png`,
            360,
            'wp-09',
        );
    });

    it.each(['bn', 'en'] as const)(
        'fits 360 with text of 130 %%, targets for a finger, %s',
        async (locale) => {
            await page.viewport(360, 800);
            await renderKitPage(node, { locale, url, props, largeText: true });

            expectFits(360);
            expect(tooSmall()).toEqual([]);
        },
    );
});

it.each([
    ['bn', 'এই রোগীকে নিবন্ধন করুন'],
    ['en', 'Register this patient'],
] as const)(
    'the form of a new patient fits 360 with large text, %s',
    async (locale, name) => {
        await page.viewport(360, 800);
        await renderKitPage(
            <HelpAPatient {...steps['not found, may register']!} />,
            { locale, url: '/hw', props, largeText: true },
        );
        await page.getByRole('button', { name }).click();

        expect(document.querySelector('#name')).not.toBeNull();
        expectFits(360);
        await expectNoAxeViolationsAll();
        await shoot(`W24c-form-360-${locale}.png`, 360, 'wp-09');
    },
);
