// The three console pages of WP-18a in a real browser: every state, bn and en, Light and Night, at
// 1440, 1024, 768, 390 and 360 px and with 130 % text. Nothing may reach past the right edge, axe
// runs with the contrast rule on, and the page can be used by the keyboard alone. Each shot is
// written as evidence (kit/test/browser-shots.ts). There is no Figma frame of their own; the
// nearest are DC-15 and DC-16.
import { router } from '@inertiajs/react';
import type { ReactElement } from 'react';
import { act, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import type { Theme } from '@/kit/test/browser-pages';
import {
    expectNoAxeViolationsAll,
    kitCommands,
} from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import ErrorScreen from '@/pages/error';
import type { Locale } from '@/types/ui-kit';
import {
    doctor,
    drawnPages,
    listOf,
    paper,
    people,
    person,
    shared,
} from './browser-fixtures';
import SharedRecordsIndex from './index';
import SharedItem from './item';
import SharedPerson from './person';

// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
// oxlint-disable-next-line typescript/unbound-method
const on = vi.mocked(router.on);

type Options = {
    onStart?: () => void;
    onHttpException?: (response: { status: number }) => false;
    onNetworkError?: () => false;
    onFinish?: () => void;
};

// The row was opened as a page: lib/who-asked.ts says so in the app, and then only the page itself speaks.
vi.mock('@/lib/who-asked', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/who-asked')>()),
    whoAsked: () => 'page',
}));

/** What the server says to every question of the page. */
function serverSays(how: 'nothing yet' | 'offline' | number) {
    const say = (options?: Options) => {
        options?.onStart?.();

        if (how === 'nothing yet') {
            return;
        }

        setTimeout(() => {
            if (how === 'offline') {
                options?.onNetworkError?.();
            } else {
                options?.onHttpException?.({ status: how });
            }
            options?.onFinish?.();
        });
    };
    reload.mockImplementation((options) => say(options as Options));
    get.mockImplementation((_url, _data, options) => say(options as Options));
}

/** The doctor pressed a row, and the server answered that it is not there any more. */
function pressedRowIsGone() {
    act(() => {
        for (const [event, listener] of on.mock.calls) {
            if (event === 'httpException') {
                (listener as (event: unknown) => unknown)({
                    detail: {
                        response: {
                            status: 404,
                            headers: { 'x-inertia': 'true' },
                        },
                    },
                    preventDefault: () => undefined,
                });
            }
        }
    });
}

afterEach(() => {
    on.mockClear();
    reload.mockReset();
    get.mockReset();
});

/** The picture has a link the server refuses, so the page asks at once. */
const refusedPictures = drawnPages(3).map((picture) => ({
    ...picture,
    url: 'data:image/png;base64,AAAA',
}));

const loadMore = async (locale: Locale) =>
    userEvent.click(
        screen.getByRole('button', {
            name: w(locale, 'data.pagination.load_more'),
        }),
    );
const picturesOpen = () =>
    waitFor(() => {
        const first = document.querySelector('main img[loading]');
        expect(
            (first as HTMLImageElement | null)?.naturalWidth,
        ).toBeGreaterThan(0);
    });

type Shot = {
    name: string;
    url: string;
    render: () => ReactElement;
    /** Brings the page into the state after it is there. */
    after?: (locale: Locale) => Promise<unknown>;
};

const main: Shot[] = [
    {
        name: 'list',
        url: shared,
        render: () => <SharedRecordsIndex {...people} />,
    },
    {
        name: 'patient',
        url: `${shared}/p2`,
        render: () => <SharedPerson {...person} />,
    },
    {
        name: 'paper',
        url: `${shared}/p2/items/i1`,
        render: () => <SharedItem {...paper} />,
        after: picturesOpen,
    },
];

const states: Shot[] = [
    {
        name: 'list-empty',
        url: shared,
        render: () => (
            <SharedRecordsIndex withdrawn={[]} people={listOf([])} mayRead />
        ),
    },
    {
        name: 'list-may-not-read',
        url: shared,
        render: () => (
            <SharedRecordsIndex
                withdrawn={[]}
                people={listOf([])}
                mayRead={false}
            />
        ),
    },
    {
        name: 'list-loading-more',
        url: shared,
        render: () => <SharedRecordsIndex {...people} />,
        after: async (locale) => {
            serverSays('nothing yet');
            await loadMore(locale);
        },
    },
    {
        name: 'list-error',
        url: shared,
        render: () => <SharedRecordsIndex {...people} />,
        after: async (locale) => {
            serverSays('offline');
            await loadMore(locale);
            await screen.findByText(
                w(locale, 'data.pagination.load_more_failed'),
            );
        },
    },
    {
        name: 'list-row-gone',
        url: shared,
        render: () => (
            <SharedRecordsIndex
                people={listOf(people.people.data.slice(1))}
                mayRead
                withdrawn={[]}
            />
        ),
        after: async (locale) => {
            serverSays('nothing yet');
            pressedRowIsGone();
            await screen.findByText(w(locale, 'console_vault.people.lost'));
        },
    },
    {
        name: 'patient-row-gone',
        url: `${shared}/p2`,
        render: () => <SharedPerson {...person} />,
        after: async (locale) => {
            serverSays('nothing yet');
            pressedRowIsGone();
            await screen.findByText(w(locale, 'console_vault.papers.lost'));
        },
    },
    {
        name: 'patient-ended',
        url: `${shared}/p2`,
        render: () => <SharedPerson {...person} />,
        after: async (locale) => {
            serverSays(404);
            pressedRowIsGone();
            await screen.findByText(w(locale, 'console_vault.ended.title'));
        },
    },
    {
        name: 'paper-empty',
        url: `${shared}/p2/items/i1`,
        render: () => <SharedItem {...paper} pages={[]} />,
    },
    {
        name: 'paper-loading',
        url: `${shared}/p2/items/i1`,
        render: () => {
            serverSays('nothing yet');

            return <SharedItem {...paper} pages={refusedPictures} />;
        },
        after: (locale) =>
            screen.findAllByText(w(locale, 'console_vault.viewer.opening')),
    },
    {
        name: 'paper-error',
        url: `${shared}/p2/items/i1`,
        render: () => {
            serverSays('offline');

            return (
                <SharedItem
                    {...paper}
                    pages={[refusedPictures[0], ...drawnPages(3).slice(1)]}
                />
            );
        },
        after: (locale) =>
            screen.findByText(w(locale, 'console_vault.viewer.broken')),
    },
    {
        name: 'paper-ended',
        url: `${shared}/p2/items/i1`,
        render: () => {
            serverSays(404);

            return <SharedItem {...paper} pages={refusedPictures} />;
        },
        after: (locale) =>
            screen.findByText(w(locale, 'console_vault.ended.title')),
    },
    {
        name: 'paper-no-right',
        url: `${shared}/p2/items/i1`,
        render: () => {
            serverSays(403);

            return <SharedItem {...paper} pages={refusedPictures} />;
        },
        after: (locale) =>
            screen.findByText(w(locale, 'feedback.error_page.403.title')),
    },
    {
        // A page of a patient who shares nothing with this doctor: the app's own 404 page.
        name: 'not-found',
        url: `${shared}/p9`,
        render: () => <ErrorScreen status={404} />,
    },
];

const looks: { locale: Locale; theme: Theme }[] = [
    { locale: 'en', theme: 'light' },
    { locale: 'bn', theme: 'light' },
    { locale: 'en', theme: 'dark' },
    { locale: 'bn', theme: 'dark' },
];

/**
 * A paper on a wide screen scrolls in its own pane, which is as high as the window. A window that
 * grows with it (browser-shots.ts) would never fit, so this shot shows what the doctor sees.
 */
async function picture(shot: Shot, name: string, width: number) {
    // The mouse of an earlier test must not colour a row.
    await userEvent.hover(document.querySelector('h1')!);

    if (!shot.name.startsWith('paper') || width < 1024) {
        await shoot(`WP18-${name}.png`, width, 'wp-18');

        return;
    }

    await kitCommands.writeEvidence(
        `WP18-${name}.png`,
        await page.screenshot({ base64: true, save: false }),
        'base64',
        'wp-18',
    );
}

/** Buttons, links and times stay whole: inside the box they stand in, a time on one line. */
function expectWhole() {
    for (const control of document.querySelectorAll('main a, main button')) {
        let box = control.parentElement;

        while (box && parseFloat(getComputedStyle(box).borderLeftWidth) === 0) {
            box = box.parentElement;
        }

        if (box) {
            const [inner, outer] = [control, box].map((element) =>
                element.getBoundingClientRect(),
            );
            expect(
                inner.left >= outer.left && inner.right <= outer.right,
                `"${control.textContent}" sticks out of its box`,
            ).toBe(true);
        }
    }

    for (const time of document.querySelectorAll('main time')) {
        expect(
            time.getClientRects(),
            `"${time.textContent}" is broken over two lines`,
        ).toHaveLength(1);
    }
}

async function open(
    shot: Shot,
    width: number,
    options: { locale: Locale; theme?: Theme; largeText?: boolean },
) {
    await page.viewport(width, 900);
    const view = await renderKitPage(shot.render(), {
        ...options,
        url: shot.url,
        props: doctor(),
    });
    await shot.after?.(options.locale);
    expectFits(width);
    expectWhole();

    if (shot.name.startsWith('paper') && width >= 1024) {
        // One scroll, that of the pane: the page itself never moves under the doctor.
        expect(document.documentElement.scrollHeight).toBeLessThanOrEqual(
            window.innerHeight,
        );
    }

    return view;
}

describe('the shared papers of the console', () => {
    it.each(
        main.flatMap((shot) =>
            looks.flatMap((look) =>
                [1440, 1024, 768, 390, 360].map((width) => ({
                    shot,
                    ...look,
                    width,
                    name: `${shot.name}-${width}-${look.locale}${look.theme === 'dark' ? '-night' : ''}`,
                })),
            ),
        ),
    )('$name', async ({ shot, width, name, ...look }) => {
        await open(shot, width, look);
        await expectNoAxeViolationsAll();
        await picture(shot, name, width);
    });

    it.each(
        [...main, ...states].flatMap((shot) =>
            (['en', 'bn'] as const).flatMap((locale) =>
                [1440, 360].map((width) => ({
                    shot,
                    locale,
                    width,
                    name: `${shot.name}-${width}-${locale}-text130`,
                })),
            ),
        ),
    )('$name', async ({ shot, width, name, locale }) => {
        await open(shot, width, { locale, largeText: true });
        await expectNoAxeViolationsAll();
        await picture(shot, name, width);
    });

    it.each(
        states.flatMap((shot) =>
            looks.map((look) => ({
                shot,
                ...look,
                name: `${shot.name}-1440-${look.locale}${look.theme === 'dark' ? '-night' : ''}`,
            })),
        ),
    )('$name', async ({ shot, name, ...look }) => {
        await open(shot, 1440, look);
        await expectNoAxeViolationsAll();
        await picture(shot, name, 1440);
    });
});

describe('the keyboard', () => {
    /** Tab until the focus is on it; the focus must be visible at every stop in the page. */
    async function tabTo(wanted: () => HTMLElement) {
        for (let press = 0; press < 40; press++) {
            await userEvent.keyboard('{Tab}');
            const now = document.activeElement as HTMLElement;

            if (now.closest('main') !== null) {
                expect(
                    getComputedStyle(now).outlineStyle,
                    `no visible focus on ${now.outerHTML.slice(0, 120)}`,
                ).not.toBe('none');
            }
            if (now === wanted()) {
                return;
            }
        }

        throw new Error('The keyboard never got there.');
    }

    it('walks from patient to patient, one stop each', async () => {
        await open(main[0], 1440, { locale: 'en' });
        await tabTo(() => screen.getByRole('link', { name: 'Kamal Hossain' }));
        await userEvent.keyboard('{Tab}');

        expect(document.activeElement).toBe(
            screen.getByRole('link', { name: people.people.data[1].name }),
        );
    });

    it('turns to a page, makes it bigger and moves the picture', async () => {
        await open(main[2], 1440, { locale: 'en' });
        await tabTo(() => screen.getByRole('button', { name: 'Go to page 2' }));
        await userEvent.keyboard('{Enter}');
        const second = screen.getByRole('figure', { name: 'Page 2 of 3' });
        expect(document.activeElement).toBe(second);
        const pane = screen.getByRole('group', { name: 'Pages of the paper' });
        await expect.poll(() => pane.scrollTop).toBeGreaterThan(300);

        await userEvent.click(screen.getByRole('button', { name: 'Bigger' }));
        expect(pane.scrollWidth).toBeGreaterThan(pane.clientWidth + 100);
        pane.focus();
        await userEvent.keyboard('{ArrowRight}{ArrowRight}');
        await expect.poll(() => pane.scrollLeft).toBeGreaterThan(0);
    });
});
