// "A doctor now" in a real browser, as an old person on a small cheap phone sees it: 360 px wide, in Bangla with large text (130 %) and in
// English. Nothing may reach past the right edge, what is pressed is at least 44 px high, axe runs with the contrast rule on real
// colours, and leaving works with the keyboard alone.
import type { ReactElement } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import InstantStart from './start';
import { startPage, waitPage } from './test-fixtures';
import InstantWait from './wait';

// The live line needs a server.
vi.mock('@/kit/queue/live', () => ({ LiveBooking: () => null }));

const props = {
    auth: { user: { id: 'u1', name: 'মোছাম্মৎ রহিমা খাতুন চৌধুরী' } },
};

const shots: { name: string; render: () => ReactElement }[] = [
    { name: 'start', render: () => <InstantStart {...startPage} /> },
    {
        name: 'start-urgent',
        render: () => <InstantStart {...startPage} isUrgent />,
    },
    {
        name: 'start-danger-first',
        render: () => (
            <InstantStart
                {...startPage}
                dangerUrl="/app/people/p1/book?to=instant"
                dangerCheckId={null}
                joinUrl={null}
            />
        ),
    },
    {
        name: 'start-closed',
        render: () => (
            <InstantStart
                {...startPage}
                state="closed"
                waitMinutes={null}
                opensAt="2027-01-15T12:00:00Z"
                joinUrl={null}
            />
        ),
    },
    {
        name: 'start-busy',
        render: () => (
            <InstantStart
                {...startPage}
                state="busy"
                waitMinutes={48}
                joinUrl={null}
            />
        ),
    },
    { name: 'wait', render: () => <InstantWait {...waitPage} /> },
    {
        name: 'wait-doctor',
        render: () => (
            <InstantWait
                {...waitPage}
                state="assigned"
                ahead={null}
                waitMinutes={null}
                waitUntil={null}
                doctor={{
                    name: 'অধ্যাপক ডা. মোহাম্মদ আব্দুল্লাহ আল মামুন',
                    degrees:
                        'MBBS (Dhaka), FCPS (Medicine), MD (Internal Medicine)',
                    bmdcNumber: 'A-12345',
                    photoUrl: null,
                }}
                callUrl="/app/calls/c1"
            />
        ),
    },
    {
        name: 'wait-ended',
        render: () => (
            <InstantWait
                {...waitPage}
                state="ended"
                ahead={null}
                waitMinutes={null}
                waitUntil={null}
                leave={null}
            />
        ),
    },
];

/** What a person can press in the page itself. For a radio button of the kit its row is measured: dot and words stand in it. */
function tooSmall(): string[] {
    return [
        ...document.querySelectorAll<HTMLElement>('main button, main a[href]'),
    ]
        .map((one) =>
            one.getAttribute('role') === 'radio'
                ? (one.parentElement ?? one)
                : one,
        )
        .filter((one) => {
            const { width, height } = one.getBoundingClientRect();

            return width > 0 && height > 0 && height < 43.5;
        })
        .map((one) => `${one.tagName} ${one.textContent}`);
}

describe('a doctor now on a small phone', () => {
    it.each(shots)(
        '$name fits 360 px in Bangla with large text (130 %)',
        async ({ render }) => {
            await page.viewport(360, 800);
            await renderKitPage(render(), {
                locale: 'bn',
                largeText: true,
                props,
            });

            expectFits(360);
            expect(tooSmall()).toEqual([]);
        },
    );

    it.each(shots)(
        '$name passes axe with real colours: Bangla in Night, English in Light',
        async ({ render }) => {
            await page.viewport(360, 800);
            const night = await renderKitPage(render(), {
                locale: 'bn',
                theme: 'dark',
                props,
            });
            await expectNoAxeViolationsAll();
            night.unmount();

            await renderKitPage(render(), { locale: 'en', props });
            expectFits(360);
            await expectNoAxeViolationsAll();
        },
    );

    it('asks before leaving, and the keyboard alone can say no', async () => {
        await page.viewport(360, 800);
        await renderKitPage(<InstantWait {...waitPage} />, {
            locale: 'bn',
            largeText: true,
            props,
        });
        const open = page.getByRole('button', {
            name: w('bn', 'queue.leave.open'),
        });
        (open.element() as HTMLElement).focus();
        await userEvent.keyboard('{Enter}');
        const dialog = page.getByRole('alertdialog');
        await expect.element(dialog).toBeVisible();

        const box = dialog.element().getBoundingClientRect();
        expect(box.left).toBeGreaterThanOrEqual(0);
        expect(box.right).toBeLessThanOrEqual(360);
        await expectNoAxeViolationsAll();
        await userEvent.keyboard('{Escape}');
        await expect.element(dialog).not.toBeInTheDocument();
        await expect.element(open).toHaveFocus();
    });

    // Pictures to look at: node_modules/.cache/dorodi-evidence. The folder name is that of the shared helper.
    it.each(
        shots.flatMap((shot) =>
            [360, 1440].flatMap((width) =>
                combinations.map((look) => ({ ...shot, width, ...look })),
            ),
        ),
    )(
        'a picture of $name at $width, $locale, $theme',
        async ({ name, render, width, locale, theme }) => {
            await page.viewport(width, 900);
            await renderKitPage(render(), {
                locale,
                theme,
                largeText: width === 360,
                props,
            });
            expectFits(width);
            await shoot(
                `wp12b-f-${name}-${width}-${locale}-${theme}.png`,
                width,
                'wp-09',
            );
        },
    );
});
