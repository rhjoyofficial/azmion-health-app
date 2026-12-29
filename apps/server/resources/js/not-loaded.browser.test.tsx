// The block of views/app.blade.php for a page whose scripts never came: both style sheets hide it, show it after eight
// seconds while the app is empty, and take it away as soon as the app has something in it. Watched in a document of its
// own, in which no script runs; the whole way with a served page is a journey of tests/site/page-journeys.mjs.
import { afterEach, describe, expect, it } from 'vite-plus/test';
import wholeSheet from '../css/app.css?inline';
import siteSheet from '../css/site.css?inline';

const NO_SCRIPT = '<noscript><p>999</p></noscript>';

async function pageOf(css: string, app: string, before = '') {
    const frame = document.createElement('iframe');
    // Without "allow-scripts" a <noscript> of the document is read as a browser without JavaScript reads it.
    frame.setAttribute('sandbox', 'allow-same-origin');
    const loaded = new Promise((resolve) => (frame.onload = resolve));
    frame.srcdoc = `<!doctype html><style>${css}</style><body><div id="app">${app}</div>${before}<div id="not-loaded"><p>Not loaded</p></div>`;
    document.body.append(frame);
    await loaded;
    const page = frame.contentDocument!;
    const block = page.getElementById('not-loaded')!;

    return {
        page,
        block,
        seen: () => block.checkVisibility({ visibilityProperty: true }),
        /** The clock of the page, set to so many milliseconds after it opened. */
        at: (ms: number) => {
            for (const animation of block.getAnimations()) {
                animation.pause();
                animation.currentTime = ms;
            }
        },
    };
}

afterEach(() => {
    document.querySelectorAll('iframe').forEach((frame) => frame.remove());
});

describe.each([
    ['app.css', wholeSheet],
    ['site.css', siteSheet],
])('a page without its scripts, %s', (_, css) => {
    it('shows the block after eight seconds, not before', async () => {
        const { seen, at } = await pageOf(css, '');

        expect(seen()).toBe(false);
        at(7_900);
        expect(seen()).toBe(false);
        at(8_100);
        expect(seen()).toBe(true);
    });

    it('never shows it beside an app that has started, however long it stands', async () => {
        const { page, block, seen, at } = await pageOf(css, '');
        at(8_100);
        page.getElementById('app')!.append(page.createElement('main'));

        expect(seen()).toBe(false);
        expect(getComputedStyle(block).display).toBe('none');
    });

    it('leaves the word to <noscript> where that speaks', async () => {
        const { block } = await pageOf(css, '', NO_SCRIPT);

        expect(getComputedStyle(block).display).toBe('none');
    });
});
