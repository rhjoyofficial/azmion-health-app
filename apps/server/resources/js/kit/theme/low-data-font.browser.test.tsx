// The low-data font rule of app.css in a real browser (plan-WP-10 decision 32): with low data on no web
// font is downloaded and the text uses the fonts of the device; switched off again without a new
// page, the web fonts come back. One test, in this order: a font fetched once stays in the
// document, so "none is fetched" can only be seen before the first switch off.
import { expect, it } from 'vite-plus/test';
import { renderKitPage } from '@/kit/test/browser-pages';

const WEB_FONTS = /Hind Siliguri|Inter Variable|JetBrains Mono/;

function fetchedFonts(): string[] {
    return performance
        .getEntriesByType('resource')
        .map((entry) => entry.name)
        .filter((name) => name.includes('.woff2'));
}

function families(): string[] {
    return [...document.querySelectorAll('[data-text]')].map(
        (element) => getComputedStyle(element).fontFamily,
    );
}

function page() {
    return (
        <main data-text>
            <h1 className="text-h1" data-text>
                স্বাস্থ্য ব্লগ
            </h1>
            <p lang="en" className="font-sans" data-text>
                Health blog
            </p>
            <p className="text-mono" data-text>
                SAMPLE-0001
            </p>
            <p className="font-mono" data-text>
                SAMPLE-0002
            </p>
        </main>
    );
}

async function show(lowData: boolean) {
    const view = await renderKitPage(page(), {
        locale: 'bn',
        props: {
            prefs: {
                locale: 'bn',
                locales: ['bn', 'en'],
                digits: 'latin',
                number_grouping: 'lakh',
                large_text: false,
                low_data: lowData,
                theme: 'light',
            },
        },
    });
    await document.fonts.ready;

    return view;
}

it('low data on: the device fonts and no font file; off: the web fonts; on again: the device fonts', async () => {
    // The page is painted with the web fonts until KitRoot has set the attribute, so it is there
    // first, as the server prints it.
    document.documentElement.dataset.lowData = '';
    const first = await show(true);
    expect(families()).toHaveLength(5);
    for (const family of families()) {
        expect(family).not.toMatch(WEB_FONTS);
    }
    expect(getComputedStyle(document.body).fontFamily).toContain('system-ui');
    expect(fetchedFonts()).toEqual([]);
    first.unmount();

    const second = await show(false);
    expect(document.documentElement).not.toHaveAttribute('data-low-data');
    expect(families().every((family) => WEB_FONTS.test(family))).toBe(true);
    await expect
        .poll(() => fetchedFonts().some((name) => name.includes('hind')))
        .toBe(true);
    second.unmount();

    await show(true);
    for (const family of families()) {
        expect(family).not.toMatch(WEB_FONTS);
    }
});
