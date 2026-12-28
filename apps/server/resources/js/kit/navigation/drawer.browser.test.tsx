// The menu drawer of a phone, in all three areas with the real menus. The drawer once was as wide as 22.5 times the size of the
// text: with text of 130 % that is 468 px, and "Close" and "Sign out" stood beside the screen of a phone.
import { router } from '@inertiajs/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { renderKitPage } from '@/kit/test/browser-pages';
import {
    expectNoAxeViolationsAll,
    kitCommands,
} from '@/kit/test/browser-setup';
import { adminNav } from './admin-nav';
import type { NavNode } from './nav-tree';

const everyKey = (nodes: readonly NavNode[]): string[] =>
    nodes.flatMap((node) => [
        ...(node.permissions ?? []),
        ...everyKey(node.children ?? []),
    ]);

const areas = {
    patient_web: { activeKey: 'home', keys: ['vault.records.read'], least: 6 },
    console: {
        activeKey: 'home',
        keys: [
            'doctors.duty_status.set_own',
            'booking.intake.read',
            'doctors.schedule.edit_own',
            'vault.records.read',
            'doctors.credentials.upload_own',
            'doctors.application.submit_own',
            'education.videos.manage_own',
        ],
        least: 11,
    },
    // Every entry of the office, as nobody has them all: each has to be reached.
    admin: { activeKey: 'home', keys: everyKey(adminNav), least: 30 },
} as const;

type Area = keyof typeof areas;

// Long, with a word that no line can hold; the server sends the name as the person wrote it.
const names = {
    en: 'Shamsunnahar Chowdhury-Rahmatullah Abdulmuttalibmohammadnurulislam',
    bn: 'শামসুন্নাহার চৌধুরী-রহমতুল্লাহ আব্দুলমুত্তালিবমোহাম্মদনুরুলইসলাম',
};

/** What a finger needs beside the drawer to press it away: what a phone of 390 has at normal text. */
const STRIP = 30;
const TOUCH = 44;

const drawer = () => document.querySelector<HTMLElement>('[role="dialog"]')!;
const buttonOf = (parent: HTMLElement, words: RegExp) =>
    [...parent.querySelectorAll<HTMLElement>('button')].find((button) =>
        words.test(button.getAttribute('aria-label') ?? ''),
    )!;
const close = () => buttonOf(drawer(), /^(Close the menu|মেনু বন্ধ করুন)$/);
const signOut = () => buttonOf(drawer(), /^(Sign out|সাইন আউট)$/);

async function openDrawer(
    area: Area,
    width: number,
    locale: 'bn' | 'en',
    largeText: boolean,
) {
    await page.viewport(width, 780);
    await renderKitPage(
        <AuthWorkArea
            surface={area}
            title="Page"
            activeKey={areas[area].activeKey}
        >
            <p>Words</p>
        </AuthWorkArea>,
        {
            locale,
            largeText,
            props: {
                auth: {
                    user: { id: 'u-1', name: names[locale] },
                    permissions: areas[area].keys,
                },
            },
        },
    );
    await expect
        .poll(() => getComputedStyle(document.documentElement).fontSize)
        .toBe(largeText ? '20.8px' : '16px');

    const toggle = buttonOf(document.body, /^(Open the menu|মেনু খুলুন)$/);
    await userEvent.click(toggle);
    await expect.poll(drawer).toBeTruthy();

    return toggle;
}

/** Every part of `element` a finger may land on belongs to it and stands on the screen. */
function missed(element: HTMLElement): string[] {
    element.scrollIntoView({ block: 'center' });
    const box = element.getBoundingClientRect();
    const said = `"${element.getAttribute('aria-label') ?? element.textContent}" ${Math.round(box.left)} to ${Math.round(box.right)}`;
    const points = [
        [box.left + 3, box.top + box.height / 2],
        [box.left + box.width / 2, box.top + box.height / 2],
        [box.right - 3, box.top + box.height / 2],
    ];

    return points.every(([x, y]) =>
        element.contains(document.elementFromPoint(x, y)),
    ) && box.right <= window.innerWidth
        ? []
        : [said];
}

/** Words that reach past the box of a parent that cuts, or past the drawer. */
function cutWords(): string[] {
    const walker = document.createTreeWalker(drawer(), NodeFilter.SHOW_TEXT);
    const cut: string[] = [];

    while (walker.nextNode()) {
        const text = walker.currentNode as Text;

        if (!text.data.trim() || text.parentElement!.closest('.sr-only')) {
            continue;
        }

        const range = document.createRange();
        range.selectNodeContents(text);
        const words = range.getBoundingClientRect();

        // In a group that is folded.
        if (words.width === 0) {
            continue;
        }

        for (
            let parent = text.parentElement;
            parent && drawer().contains(parent);
            parent = parent.parentElement
        ) {
            const box = parent.getBoundingClientRect();
            const cuts =
                parent === drawer() ||
                getComputedStyle(parent).overflowX !== 'visible';

            if (
                cuts &&
                (words.right > box.right + 0.5 || words.left < box.left - 0.5)
            ) {
                cut.push(text.data);
                break;
            }
        }
    }

    return cut;
}

/** Words that stand on the words of a neighbour, or reach out of their own row. */
function wordsOutOfTheirRow(): string[] {
    return [...drawer().querySelectorAll<HTMLElement>('nav a, nav li > button')]
        .filter((row) => row.getClientRects().length > 0)
        .filter((row) =>
            [...row.querySelectorAll('span')].some((part) => {
                const words = part.getBoundingClientRect();
                const box = row.getBoundingClientRect();

                return (
                    !part.closest('.sr-only') &&
                    (words.top < box.top - 0.5 ||
                        words.bottom > box.bottom + 0.5)
                );
            }),
        )
        .map((row) => row.textContent ?? '');
}

async function openEveryGroup() {
    for (;;) {
        const folded = drawer().querySelector<HTMLElement>(
            'nav button[aria-expanded="false"]',
        );

        if (!folded) {
            return;
        }

        folded.click();
        await expect
            .poll(() => folded.getAttribute('aria-expanded'))
            .toBe('true');
    }
}

// The router methods are vi.fn() mocks (browser-setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

beforeEach(() => post.mockClear());

const looks = (Object.keys(areas) as Area[]).flatMap((area) =>
    [360, 390].flatMap((width) =>
        [false, true].flatMap((largeText) =>
            (['bn', 'en'] as const).map((locale) => ({
                area,
                width,
                largeText,
                locale,
                text: largeText ? '130 %' : '100 %',
            })),
        ),
    ),
);

describe.each(looks)(
    '$area, $width px, text of $text, $locale',
    ({ area, width, largeText, locale }) => {
        it('leaves a strip of the page free, and a press on it closes the drawer', async () => {
            const toggle = await openDrawer(area, width, locale, largeText);
            const box = drawer().getBoundingClientRect();

            expect(box.left).toBe(0);
            expect(width - box.right).toBeGreaterThanOrEqual(STRIP);

            await userEvent.click(
                document.querySelector('[data-slot="sheet-overlay"]')!,
                { position: { x: width - STRIP / 2, y: 400 } },
            );
            await expect.poll(drawer).toBeNull();
            expect(document.activeElement).toBe(toggle);
        });

        it('has every entry, Close and Sign out under the finger, with all their words', async () => {
            const shoot = async (state: string) => {
                if (width === 360) {
                    const png = await page.screenshot({
                        base64: true,
                        save: false,
                    });
                    await kitCommands.writeEvidence(
                        `drawer-${area.replace('_', '-')}-${width}-${locale}${largeText ? '-text130' : ''}${state}.png`,
                        png,
                        'base64',
                    );
                }
            };

            await openDrawer(area, width, locale, largeText);
            await shoot('');
            await openEveryGroup();
            await shoot('-open');
            const entries = [
                ...drawer().querySelectorAll<HTMLElement>(
                    'nav a, nav li > button',
                ),
            ];

            expect(entries.length).toBeGreaterThanOrEqual(areas[area].least);
            expect([...entries, close(), signOut()].flatMap(missed)).toEqual(
                [],
            );
            expect(
                [...entries, signOut()]
                    .filter(
                        (entry) =>
                            entry.getBoundingClientRect().height < TOUCH - 0.5,
                    )
                    .map((entry) => entry.textContent),
            ).toEqual([]);
            expect(cutWords()).toEqual([]);
            expect(wordsOutOfTheirRow()).toEqual([]);

            await userEvent.click(signOut());
            expect(post).toHaveBeenCalledTimes(1);
            await userEvent.click(close());
            await expect.poll(drawer).toBeNull();
        });
    },
);

describe.each(Object.keys(areas) as Area[])(
    '%s, 360 px, large text',
    (area) => {
        it('keeps the focus in the drawer, and no rule of axe is broken', async () => {
            const toggle = await openDrawer(area, 360, 'bn', true);
            await expect
                .poll(() => drawer().contains(document.activeElement))
                .toBe(true);

            // From the first to the last and round again, and back over the first.
            signOut().focus();
            await userEvent.keyboard('{Tab}');
            expect(document.activeElement).toBe(close());
            await userEvent.keyboard('{Shift>}{Tab}{/Shift}');
            expect(document.activeElement).toBe(signOut());

            await expectNoAxeViolationsAll();
            await userEvent.keyboard('{Escape}');
            await expect.poll(drawer).toBeNull();
            expect(document.activeElement).toBe(toggle);
        });
    },
);

it('is as wide as before where the screen has room: 360 px beside a strip of 30 on a phone of 390', async () => {
    await openDrawer('patient_web', 390, 'en', false);
    expect(drawer().getBoundingClientRect().width).toBe(360);
});
