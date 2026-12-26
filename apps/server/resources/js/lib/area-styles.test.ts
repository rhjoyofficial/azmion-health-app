// A visit from the website into another area fetches the whole stylesheet first, once (NFR-03).
import { beforeEach, expect, it, vi } from 'vite-plus/test';

const sheets = () => [
    ...document.head.querySelectorAll<HTMLLinkElement>(
        'link[rel="stylesheet"]',
    ),
];

async function fresh(named: boolean) {
    vi.resetModules();
    document.head.innerHTML = named
        ? '<meta name="app-styles" content="/build/assets/app-1.css">'
        : '';

    return (await import('./area-styles')).loadStylesOf;
}

/** Has the promise settled after everything that waits has run? */
async function settled(promise: Promise<void>) {
    let done = false;
    void promise.then(() => (done = true));
    await new Promise((next) => setTimeout(next));

    return done;
}

let loadStylesOf: Awaited<ReturnType<typeof fresh>>;

beforeEach(async () => {
    loadStylesOf = await fresh(true);
});

it('from page to page of the website nothing is fetched', async () => {
    await loadStylesOf('website/faq');

    expect(sheets()).toEqual([]);
});

it('the first page of another area waits for the whole stylesheet, the next one has it', async () => {
    const first = loadStylesOf('patient/home');

    expect(await settled(first)).toBe(false);
    expect(sheets().map((sheet) => sheet.getAttribute('href'))).toEqual([
        '/build/assets/app-1.css',
    ]);

    sheets()[0]!.dispatchEvent(new Event('load'));

    expect(await settled(first)).toBe(true);
    await loadStylesOf('console/home');
    expect(sheets()).toHaveLength(1);
});

it('a stylesheet that does not come holds no page back, and is asked for again', async () => {
    const first = loadStylesOf('patient/home');
    sheets()[0]!.dispatchEvent(new Event('error'));

    expect(await settled(first)).toBe(true);
    expect(sheets()).toEqual([]);

    void loadStylesOf('patient/home');
    expect(sheets()).toHaveLength(1);
});

it('a document that began in another area has the whole stylesheet', async () => {
    loadStylesOf = await fresh(false);
    await loadStylesOf('patient/home');

    expect(sheets()).toEqual([]);
});
