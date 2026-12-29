// The message texts and the message log in the real browser (plan-WP-15, group C): nothing wider than a phone of 360 with text of 130 %,
// axe with the contrast rule on, targets of 44 px, and a picture of each to look at.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import MessageLog from '@/pages/admin/message-log/index';
import { logPage } from '@/pages/admin/message-log/samples';
import MessageTexts from './index';
import { adminPage, mailPage, textList, textPage } from './samples';
import MessageText from './show';

const props = {
    auth: { user: { id: 'u', name: 'Rafiq Hasan' }, permissions: [] },
};

const pages: Record<string, { url: string; node: ReactElement }> = {
    texts: {
        url: '/admin/message-texts',
        node: <MessageTexts {...textList()} />,
    },
    'text-editor': {
        url: '/admin/message-texts/v-1',
        node: <MessageText {...textPage()} />,
    },
    'text-admin': {
        url: '/admin/message-texts/v-1',
        node: <MessageText {...adminPage()} />,
    },
    'text-mail': {
        url: '/admin/message-texts/v-1',
        node: <MessageText {...mailPage()} />,
    },
    log: { url: '/admin/message-log', node: <MessageLog {...logPage()} /> },
    'log-search': {
        url: '/admin/message-log?search=1',
        node: <MessageLog {...logPage({ searchedFor: '01XXXXXX123' })} />,
    },
    'log-over': {
        url: '/admin/message-log?search=1',
        node: <MessageLog {...logPage({ rows: null, isSearchOver: true })} />,
    },
};

/** Buttons, links and boxes of the page itself that are smaller than a finger. */
function tooSmall(): string[] {
    const targets = document.querySelectorAll<HTMLElement>(
        'main button, main a[href], main select, main input:not([type=radio])',
    );

    return [...targets]
        .filter((one) => {
            const { width, height } = one.getBoundingClientRect();

            return width > 0 && height < 43.5;
        })
        .map((one) => `${one.tagName} "${one.textContent?.slice(0, 30)}"`);
}

/** Words of a list to choose from that its box has no room for once they are chosen: a box cuts them at its end and says nothing. */
function cutChoices(): string[] {
    const pen = document.createElement('canvas').getContext('2d')!;

    return [
        ...document.querySelectorAll<HTMLSelectElement>('main select'),
    ].flatMap((box) => {
        const look = getComputedStyle(box);
        const sum = (...sides: string[]) =>
            sides.reduce((all, side) => all + parseFloat(side), 0);
        const wide = box.clientWidth - sum(look.paddingLeft, look.paddingRight);
        const mayWrap = look.whiteSpace === 'normal';
        const wideOf = (words: string) => pen.measureText(words).width;
        pen.font = `${look.fontWeight} ${look.fontSize} ${look.fontFamily}`;

        return [...box.options]
            .filter((option) => {
                option.selected = true;
                const lines: string[] = [];

                for (const word of mayWrap
                    ? option.text.split(' ')
                    : [option.text]) {
                    const longer = `${lines.at(-1)} ${word}`;

                    if (lines.length > 0 && wideOf(longer) <= wide) {
                        lines[lines.length - 1] = longer;
                    } else {
                        lines.push(word);
                    }
                }

                const high =
                    box.clientHeight - sum(look.paddingTop, look.paddingBottom);

                return (
                    lines.some((line) => wideOf(line) > wide + 1) ||
                    lines.length * parseFloat(look.lineHeight) > high + 1
                );
            })
            .map(({ text }) => `"${text}" in ${Math.round(wide)}`);
    });
}

/** Words that run over the edge of the card they stand in: the page still fits, because the frame around the cards cuts them. */
function outOfCards(): string[] {
    return [...document.querySelectorAll<HTMLElement>('main li:has(dl)')]
        .flatMap((card) => {
            const look = getComputedStyle(card);
            const edge =
                card.getBoundingClientRect().right -
                parseFloat(look.paddingRight) -
                parseFloat(look.borderRightWidth);

            return [...card.querySelectorAll<HTMLElement>('*')]
                .filter((one) => one.childElementCount === 0)
                .map((one) => {
                    const words = document.createRange();
                    words.selectNodeContents(one);

                    return {
                        text: one.textContent,
                        over: words.getBoundingClientRect().right - edge,
                    };
                });
        })
        .filter(({ over }) => over > 1)
        .map(({ text, over }) => `"${text}" by ${Math.round(over)}`);
}

/** How many lines the words of the page that say exactly this take, one number for each place. */
function linesOf(words: string): number[] {
    return [...document.querySelectorAll<HTMLElement>('main *')]
        .filter(
            (one) =>
                one.childElementCount === 0 &&
                one.textContent === words &&
                one.getBoundingClientRect().width > 1,
        )
        .map((one) => {
            const all = document.createRange();
            all.selectNodeContents(one);

            return new Set(
                [...all.getClientRects()].map(({ top }) => Math.round(top)),
            ).size;
        });
}

it.each(['bn', 'en'] as const)(
    'a masked number stays on one line on a phone with text of 130 %, %s',
    async (locale) => {
        await page.viewport(360, 800);
        await renderKitPage(pages.log.node, {
            locale,
            url: pages.log.url,
            props,
            largeText: true,
        });

        expect(linesOf('01XXXXXX123')).toEqual([1, 1, 1]);
        expectFits(360);
    },
);

it.each(
    (['texts', 'log'] as const).flatMap((name) =>
        (['bn', 'en'] as const).flatMap((locale) =>
            [true, false].map((largeText) => ({ name, locale, largeText })),
        ),
    ),
)(
    'cuts no words in the boxes to choose from on a phone, $name, $locale, large text $largeText',
    async ({ name, locale, largeText }) => {
        await page.viewport(360, 800);
        await renderKitPage(pages[name].node, {
            locale,
            url: pages[name].url,
            props,
            largeText,
        });

        expect(cutChoices()).toEqual([]);
    },
);

it.each(
    (['texts', 'log'] as const).flatMap((name) =>
        (['bn', 'en'] as const).map((locale) => ({ name, locale })),
    ),
)(
    'keeps the words inside their card on a phone with large text, $name, $locale',
    async ({ name, locale }) => {
        await page.viewport(360, 800);
        await renderKitPage(pages[name].node, {
            locale,
            url: pages[name].url,
            props,
            largeText: true,
        });

        expect(document.querySelectorAll('main li dl').length).toBeGreaterThan(
            1,
        );
        expect(outOfCards()).toEqual([]);
    },
);

describe.each(Object.entries(pages))('%s', (name, { url, node }) => {
    it.each(
        combinations.flatMap((look) =>
            [360, 1440].map((width) => ({ ...look, width })),
        ),
    )('$theme, $locale, $width', async ({ theme, locale, width }) => {
        await page.viewport(width, 900);
        await renderKitPage(node, { theme, locale, url, props });

        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W15C-${name}-${width}-${locale}-${theme}.png`,
            width,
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
            await shoot(`W15C-${name}-360-${locale}-text130.png`, 360, 'wp-09');
        },
    );
});

it.each(combinations)(
    'the last question before publishing, on a phone, $theme, $locale',
    async ({ theme, locale }) => {
        await page.viewport(360, 800);
        await renderKitPage(<MessageText {...adminPage()} />, {
            theme,
            locale,
            url: '/admin/message-texts/v-1',
            props,
        });
        await userEvent.click(
            page.getByRole('button', {
                name: w(locale, 'message_texts.publish'),
                exact: true,
            }),
        );

        await expect.element(page.getByRole('alertdialog')).toBeInTheDocument();
        expectFits(360);
        await expectNoAxeViolationsAll();
        await shoot(
            `W15C-text-publish-360-${locale}-${theme}.png`,
            360,
            'wp-09',
        );
    },
);
