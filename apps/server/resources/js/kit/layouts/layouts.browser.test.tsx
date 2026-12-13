// R16 (verifier round 1, MEDIUM 1): the five layouts on a 360 px phone, at normal text and at 130 %
// text (FR-WEB-07 large text), in a real browser. Each must fit the width (no sideways scroll) and
// leaves a screenshot in sdlc/0001-health-app-build/evidence/wp-06/.
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import AdminLayoutDemo from '@/pages/dev/ui-kit/layouts/admin';
import ConsoleLayoutDemo from '@/pages/dev/ui-kit/layouts/console';
import LiteLayoutDemo from '@/pages/dev/ui-kit/layouts/lite';
import PatientLayoutDemo from '@/pages/dev/ui-kit/layouts/patient';
import WebsiteLayoutDemo from '@/pages/dev/ui-kit/layouts/website';
import { renderKitPage } from '@/kit/test/browser-pages';
import { kitCommands } from '@/kit/test/browser-setup';

const switches = {
    lang: null,
    theme: null,
    digits: null,
    large: null,
    low: null,
    brand: null,
};

const layouts = {
    website: WebsiteLayoutDemo,
    patient: PatientLayoutDemo,
    console: ConsoleLayoutDemo,
    admin: AdminLayoutDemo,
    lite: LiteLayoutDemo,
};

/** The innermost elements that reach past the right edge (named in a failure). */
function pastTheEdge(): string[] {
    const edge = document.documentElement.clientWidth + 0.5;
    const past = [...document.body.querySelectorAll<HTMLElement>('*')].filter(
        (element) => element.getBoundingClientRect().right > edge,
    );

    return past
        .filter(
            (element) =>
                !past.some(
                    (other) => other !== element && element.contains(other),
                ),
        )
        .map((element) => {
            const named = element.closest(
                '[aria-label], button, a, p, h1, h2, h3, li',
            );

            return `${element.tagName.toLowerCase()} in <${named?.tagName.toLowerCase() ?? '?'} ${named?.getAttribute('aria-label') ?? ''}> "${named?.textContent?.slice(0, 40) ?? ''}" class="${named?.getAttribute('class') ?? ''}" right=${Math.round(element.getBoundingClientRect().right)}`;
        });
}

async function shoot(name: string): Promise<void> {
    const png = await page.screenshot({ base64: true, save: false });
    await kitCommands.writeEvidence(name, png, 'base64');
}

describe.each([
    { text: 'normal', largeText: false, suffix: '' },
    { text: '130 %', largeText: true, suffix: '-text130' },
])('360 px phone, $text text', ({ largeText, suffix }) => {
    it.each(Object.entries(layouts))(
        '%s fits and is shot',
        async (name, Layout) => {
            await page.viewport(360, 780);
            await renderKitPage(<Layout state="filled" switches={switches} />, {
                locale: 'bn',
                largeText,
                url: `/dev/ui-kit/layouts/${name}`,
                props: { state: 'filled', switches },
            });

            expect(getComputedStyle(document.documentElement).fontSize).toBe(
                largeText ? '20.8px' : '16px',
            );
            expect(pastTheEdge()).toEqual([]);
            expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(
                360,
            );

            await shoot(`layout-${name}-360${suffix}.png`);
        },
    );
});

/**
 * Where the first word of the page title (the h1) sits, against the title's own box. An ellipsis
 * or a clip leaves the word's real box reaching past the title's box.
 */
function firstWordOfTitle() {
    const title = document.querySelector('h1')!;
    const walker = document.createTreeWalker(title, NodeFilter.SHOW_TEXT);
    let text = walker.nextNode() as Text | null;

    while (text && text.data.trim() === '') {
        text = walker.nextNode() as Text | null;
    }

    const start = text!.data.search(/\S/);
    const length = text!.data.slice(start).search(/\s|$/);
    const range = document.createRange();
    range.setStart(text!, start);
    range.setEnd(text!, start + length);

    const word = range.getBoundingClientRect();
    const box = title.getBoundingClientRect();
    const lineHeight = parseFloat(getComputedStyle(title).lineHeight);

    const wordLines = new Set(
        [...range.getClientRects()].map((rect) => Math.round(rect.top)),
    ).size;

    return {
        wordLines,
        word: text!.data.slice(start, start + length),
        inside:
            word.width > 0 &&
            word.left >= box.left - 0.5 &&
            word.right <= box.right + 0.5 &&
            word.right <= document.documentElement.clientWidth,
        lines: Math.round(box.height / lineHeight),
    };
}

describe.each([{ locale: 'bn' as const }, { locale: 'en' as const }])(
    '360 px phone, large text, $locale: the page title stays readable',
    ({ locale }) => {
        it.each(Object.entries(layouts))(
            '%s shows the first word of its title in full, on at most two lines',
            async (name, Layout) => {
                await page.viewport(360, 780);
                await renderKitPage(
                    <Layout state="filled" switches={switches} />,
                    {
                        locale,
                        largeText: true,
                        url: `/dev/ui-kit/layouts/${name}`,
                        props: { state: 'filled', switches },
                    },
                );

                const title = firstWordOfTitle();

                expect({ word: title.word, inside: title.inside }).toEqual({
                    word: title.word,
                    inside: true,
                });
                expect(title.lines).toBeLessThanOrEqual(2);
            },
        );

        it.each(Object.entries(layouts))(
            '%s never splits the first word of its title across lines',
            async (name, Layout) => {
                await page.viewport(360, 780);
                await renderKitPage(
                    <Layout state="filled" switches={switches} />,
                    {
                        locale,
                        largeText: true,
                        url: `/dev/ui-kit/layouts/${name}`,
                        props: { state: 'filled', switches },
                    },
                );

                const title = firstWordOfTitle();

                expect({ word: title.word, lines: title.wordLines }).toEqual({
                    word: title.word,
                    lines: 1,
                });
            },
        );
    },
);
