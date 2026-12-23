// Draws the still pictures of the sample health videos (plan-WP-10 decision 24b): one cover for each video of
// videos.json and one card for each clip. Called by make-sample-videos.ps1, never alone:
//   node scripts/draw-sample-videos.mjs <folder of the covers> <folder of the cards> <card>=<colour> ...
// A browser draws them, with the product's own font file, because it joins Bangla letters the right way; a drawing
// program often does not. Everything in the pictures is ours: words, plain shapes, colours.
import { mkdir, readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const [coversDir, cardsDir, ...cards] = process.argv.slice(2);
const server = fileURLToPath(new URL('../apps/server/', import.meta.url));
const { chromium } = createRequire(`${server}package.json`)('playwright');

// topic => its colour and its simple shape (a viewBox of 100 x 100)
const looks = {
    sample_diabetes: ['#0e7c74', '<path d="M50 12C66 36 78 50 78 65a28 28 0 0 1-56 0c0-15 12-29 28-53Z"/>'],
    sample_blood_pressure: [
        '#9b2f45',
        '<path d="M50 86C20 62 12 48 12 34a19 19 0 0 1 38-6 19 19 0 0 1 38 6c0 14-8 28-38 52Z"/>',
    ],
    sample_child_health: [
        '#2f5f9e',
        '<circle cx="50" cy="28" r="18"/><path d="M18 90a32 32 0 0 1 64 0Z"/>',
    ],
    sample_nutrition: ['#4f7a24', '<path d="M14 82C10 36 40 12 88 14c2 48-22 78-64 70l22-32-32 30Z"/>'],
};

async function font(file) {
    const bytes = await readFile(`${server}node_modules/@fontsource/hind-siliguri/files/${file}`);

    return `url(data:font/woff2;base64,${bytes.toString('base64')}) format('woff2')`;
}

const style = `
    @font-face { font-family: Site; font-weight: 600; src: ${await font('hind-siliguri-latin-600-normal.woff2')}; }
    @font-face { font-family: Site; font-weight: 600; src: ${await font('hind-siliguri-bengali-600-normal.woff2')}; unicode-range: U+0951-0952, U+0964-0965, U+0980-09FE, U+200C-200D, U+25CC; }
    * { box-sizing: border-box; margin: 0; }
    body { width: 1280px; height: 720px; font: 600 88px/1.35 Site; color: #fff; overflow: hidden; }
    main { position: relative; width: 100%; height: 100%; padding: 72px; display: flex; flex-direction: column; justify-content: flex-end; }
    svg { position: absolute; right: 48px; top: 40px; width: 380px; height: 380px; fill: #fff; opacity: .2; }
    h1 { font: inherit; position: relative; max-width: 1050px; text-wrap: balance; }
    .card { justify-content: center; align-items: center; gap: 12px; font-size: 128px; line-height: 1.3; }
`;

const escape = (text) => text.replace(/[&<>]/g, (sign) => `&#${sign.charCodeAt(0)};`);
const sheet = (colour, body) =>
    `<!doctype html><meta charset="utf-8"><style>${style}</style><body style="background:${colour}">${body}`;

const videos = JSON.parse(await readFile(resolve(coversDir, 'videos.json'), 'utf8'));
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1280, height: 720 } });

async function draw(html, path) {
    await page.setContent(html);
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({ path });
}

await mkdir(cardsDir, { recursive: true });
for (const card of cards) {
    const [name, colour] = card.split('=');
    await draw(
        sheet(colour, '<main class="card"><div>নমুনা</div><div>Sample</div></main>'),
        resolve(cardsDir, `${name}.png`),
    );
}
for (const video of videos) {
    const [colour, shape] = looks[video.topic];
    await draw(
        sheet(
            colour,
            `<main lang="${video.language}"><svg viewBox="0 0 100 100">${shape}</svg><h1>${escape(video.title)}</h1></main>`,
        ),
        resolve(coversDir, `${video.cover}.png`),
    );
}

await browser.close();
