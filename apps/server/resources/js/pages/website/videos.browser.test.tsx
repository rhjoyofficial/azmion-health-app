// The two public video pages in a real browser (plan-WP-10 decisions 24 and 38): contrast in Light and Night, nothing past
// the edge at any width, large text, the size of what a finger touches, and where the parts stand.
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import type { Theme } from '@/kit/test/browser-pages';
import {
    combinations,
    noVideos,
    renderKitPage,
    siteVideoProps,
    siteVideosProps,
} from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { siteProps } from '@/kit/test/site-props';
import type { Locale } from '@/types/ui-kit';
import Video from './video';
import Videos from './videos';

const propsFor = (
    locale: Locale,
    theme: Theme = 'light',
    largeText = false,
) => ({
    sidebar: undefined,
    prefs: { ...siteProps(locale).prefs, theme, large_text: largeText },
});

const PAGES: [name: string, (locale: Locale) => React.ReactElement][] = [
    ['the list', (locale) => <Videos {...siteVideosProps(locale)} />],
    [
        'the list of a language without a video',
        (locale) => <Videos {...siteVideosProps(locale, noVideos)} />,
    ],
    ['a video', (locale) => <Video {...siteVideoProps(locale)} />],
    [
        'a video without a cover',
        (locale) => <Video {...siteVideoProps(locale, { picture: null })} />,
    ],
];

/** The controls that are smaller than a finger; a card is pressed anywhere. */
const smallControls = () =>
    [
        ...document.querySelectorAll<HTMLElement>(
            'main a, main button, main input:not([type="hidden"])',
        ),
    ]
        .filter(
            (element) =>
                getComputedStyle(element, '::after').position !== 'absolute',
        )
        .filter((element) => element.getBoundingClientRect().height < 43.9)
        .map((element) => `${element.tagName}.${element.className}`);

const box = (selector: string) =>
    document.querySelector(selector)!.getBoundingClientRect();

describe.each(PAGES)('%s', (_name, view) => {
    it.each(combinations)(
        'passes axe with contrast: $theme, $locale',
        async (combo) => {
            await page.viewport(1280, 900);
            await renderKitPage(view(combo.locale), {
                ...combo,
                props: propsFor(combo.locale, combo.theme),
            });

            await expectNoAxeViolationsAll();
        },
    );

    it.each([
        [320, true],
        [360, false],
        [360, true],
        [390, false],
        [640, true],
        [768, true],
        [1024, true],
        [1440, false],
    ])('fits %i px, large text %s', async (width, largeText) => {
        await page.viewport(width, 900);
        await renderKitPage(view('bn'), {
            locale: 'bn',
            props: propsFor('bn', 'light', largeText),
        });

        expectFits(width);
        expect(smallControls()).toEqual([]);
    });
});

it.each([
    [360, 1],
    [640, 2],
    [1024, 3],
    [1440, 4],
])(
    'at %i px %i cards stand in a row, each cover 16:9',
    async (width, inARow) => {
        await page.viewport(width, 900);
        await renderKitPage(<Videos {...siteVideosProps('en')} />, {
            props: propsFor('en'),
        });
        const cards = [...document.querySelectorAll('main article')];
        const top = cards[0]!.getBoundingClientRect().top;

        expect(
            cards.filter((card) => card.getBoundingClientRect().top === top),
        ).toHaveLength(inARow);
        const cover = cards[0]!.firstElementChild!.getBoundingClientRect();
        expect(cover.width / cover.height).toBeCloseTo(16 / 9, 1);
    },
);

it.each([
    [390, 'below'],
    [768, 'below'],
    [1024, 'beside'],
    [1440, 'beside'],
])('at %i px "More videos" stands %s the player', async (width, place) => {
    await page.viewport(width, 900);
    await renderKitPage(<Video {...siteVideoProps('en')} />, {
        props: propsFor('en'),
    });
    const player = box('main video');
    const more = box('#more-videos');

    if (place === 'beside') {
        expect(more.left).toBeGreaterThan(player.right);
        expect(more.top).toBeLessThan(player.bottom);
    } else {
        expect(more.top).toBeGreaterThan(box('main h1').bottom);
    }
    // The button to play and both sizes are in sight without scrolling.
    expect(box('main [role="group"]').bottom).toBeLessThan(900);
});

it('on a phone the topics scroll sideways, and the chosen one is in sight', async () => {
    await page.viewport(360, 900);
    await renderKitPage(
        <Videos
            {...siteVideosProps('en', {
                filters: { q: null, topic: 'nutrition' },
            })}
        />,
        { props: propsFor('en') },
    );
    const row = document.querySelector('main [role="group"]')!;

    expect(row.scrollWidth).toBeGreaterThan(row.clientWidth);
    const chosen = row.querySelector('[aria-pressed="true"]')!;
    expect(chosen.getBoundingClientRect().right).toBeLessThanOrEqual(
        row.getBoundingClientRect().right + 1,
    );
});

it('with 130 % text on a narrow phone no title of "More videos" is cut', async () => {
    await page.viewport(360, 900);
    await renderKitPage(<Video {...siteVideoProps('bn')} />, {
        locale: 'bn',
        props: propsFor('bn', 'light', true),
    });
    const titles = [
        ...document.querySelectorAll<HTMLElement>(
            '[aria-labelledby="more-videos"] h3',
        ),
    ];

    expect(titles.length).toBeGreaterThan(0);
    expect(
        titles
            .filter(
                ({ scrollHeight, clientHeight }) => scrollHeight > clientHeight,
            )
            .map(({ textContent }) => textContent),
    ).toEqual([]);
});
