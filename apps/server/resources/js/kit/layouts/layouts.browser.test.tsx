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
