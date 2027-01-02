// The duty desk and the whole line (plan-WP-12 decisions 38 to 41) in a real browser: a phone and a desk, Bangla and English, Light and
// Night, and the phone with large text. Nothing past the edge, axe with the real colours, nothing too small to press.
import type { ReactElement } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import DutyDesk from './index';
import DutyLine from './queue';
import { desk, line, offer, patient, waitingValue, waits } from './samples';

vi.mock('@/lib/echo', () => ({ useEcho: () => undefined }));

/** What is pressed is 44 px high. The three segments of the switch are the kit's own control (SegmentedControl, 36 px in its frame). */
function tooSmall(): string[] {
    return [
        ...document.querySelectorAll<HTMLElement>(
            ':is(main, [role="alertdialog"]) :is(a[href], button:not([role="radio"]), select, textarea)',
        ),
    ]
        .filter((element) => element.checkVisibility())
        .filter((element) => element.closest('[aria-hidden="true"]') === null)
        .filter((element) => element.getBoundingClientRect().height < 43.5)
        .map((element) => element.textContent ?? '');
}

const pages: [string, ReactElement][] = [
    ['the desk while nobody is offered', <DutyDesk key="quiet" {...desk} />],
    ['an offer', <DutyDesk key="offer" {...desk} offer={offer} />],
    [
        'the patient after the yes',
        <DutyDesk key="patient" {...desk} switch="busy" patient={patient} />,
    ],
    [
        'no shift',
        <DutyDesk
            key="closed"
            {...desk}
            shiftEndsAt={null}
            switch={null}
            waiting={0}
            doctors={0}
        />,
    ],
    [
        'the line',
        <DutyLine
            key="line"
            {...line}
            rows={[{ ...waits, name: patient.name }, ...line.rows.slice(1)]}
        />,
    ],
    [
        'an empty line',
        <DutyLine key="empty" {...line} rows={[]} nextUrl={null} />,
    ],
];

describe('a dangerous value waits, and a patient is offered', () => {
    it.each(
        combinations.flatMap((mode) =>
            [360, 1440].map((width) => ({ ...mode, width })),
        ),
    )(
        'fits, reads and can be pressed: $width $locale $theme',
        async ({ width, locale, theme }) => {
            await page.viewport(width, 900);
            await renderKitPage(<DutyDesk {...desk} offer={offer} />, {
                locale,
                theme,
                largeText: width === 360,
                props: { dutyAlerts: { ...waitingValue, waiting: 12 } },
            });
            await expectNoAxeViolationsAll(document.body);
            expectFits(width);
            expect(tooSmall()).toEqual([]);
        },
    );
});

describe.each(pages)('%s', (_name, element) => {
    it.each(
        combinations.flatMap((mode) =>
            [360, 1440].map((width) => ({ ...mode, width })),
        ),
    )(
        'fits, reads and can be pressed: $width $locale $theme',
        async ({ width, locale, theme }) => {
            await page.viewport(width, 900);
            await renderKitPage(element, { locale, theme });
            await expectNoAxeViolationsAll(document.body);
            expectFits(width);
            expect(tooSmall()).toEqual([]);
        },
    );

    it.each(['bn', 'en'] as const)(
        '360 wide with large text, %s',
        async (locale) => {
            await renderNarrow(element, { locale });
            await expectFitsNarrow();
        },
    );
});

it.each(combinations)(
    'the question before a patient is given by hand fits a phone: $locale $theme',
    async ({ locale, theme }) => {
        await page.viewport(360, 780);
        await renderKitPage(<DutyLine {...line} />, { locale, theme });
        await userEvent.click(
            page.getByRole('button', {
                name: w(locale, 'duty_desk.line.of', {
                    action: w(locale, 'duty_desk.line.offer'),
                    name: waits.name!,
                }),
            }),
        );
        await expect.element(page.getByRole('alertdialog')).toBeVisible();
        await expectNoAxeViolationsAll(document.body);
        expectFits(360);
        expect(tooSmall()).toEqual([]);
    },
);

it('the keyboard stands on the offer when it comes, and the yes is the next stop', async () => {
    await page.viewport(1440, 900);
    await renderKitPage(<DutyDesk {...desk} offer={offer} />);

    await expect
        .poll(() => document.activeElement?.textContent)
        .toBe(w('en', 'duty_desk.offer.title'));
    await userEvent.keyboard('{Tab}');
    expect(document.activeElement?.textContent).toContain(
        w('en', 'duty_desk.offer.accept'),
    );
});
