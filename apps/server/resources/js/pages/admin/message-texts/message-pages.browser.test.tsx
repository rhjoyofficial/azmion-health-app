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
