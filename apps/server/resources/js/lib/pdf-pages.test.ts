// The pinned pdf.js (plan-WP-18 decision 7): the version, how a stranger's PDF is opened, and that
// the files it reads come from our own build.
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import type { DocumentInitParameters } from 'pdfjs-dist/types/src/display/api';
import { describe, expect, it } from 'vite-plus/test';
import { pdfjsFiles } from '@/build/pdfjs-files';
import { PDFJS_FOLDER, PDFJS_VERSION, PDFJS_WORKER } from './pdf-files';
import { MAX_IMAGE_PIXELS, pdfOptions } from './pdf-pages';

const root = process.cwd();
const read = (path: string) => readFileSync(join(root, path), 'utf8');

function scripts(folder: string): string[] {
    return readdirSync(join(root, folder), { withFileTypes: true }).flatMap(
        (entry) =>
            entry.isDirectory()
                ? scripts(`${folder}/${entry.name}`)
                : /\.tsx?$/.test(entry.name)
                  ? [`${folder}/${entry.name}`]
                  : [],
    );
}

describe('the pinned version', () => {
    it('is one exact version, the same in the package file, on disk and in the address', () => {
        const wanted = JSON.parse(read('package.json')).dependencies;
        const installed = JSON.parse(
            read('node_modules/pdfjs-dist/package.json'),
        );

        expect(wanted['pdfjs-dist']).toBe(PDFJS_VERSION);
        expect(installed.version).toBe(PDFJS_VERSION);
        expect(installed.license).toBe('Apache-2.0');
        expect(PDFJS_FOLDER).toContain(PDFJS_VERSION);
    });

    it('holds no eval, in the page and in the worker', () => {
        for (const file of ['pdf.min.mjs', 'pdf.worker.min.mjs']) {
            const code = read(`node_modules/pdfjs-dist/legacy/build/${file}`);
            const made = code.match(/(?<![\w$.])(?:eval|Function)\([^)]*\)/g);

            // How old browsers find their global object: a fixed text, reached only without globalThis.
            expect(made ?? []).toEqual(['Function("return this")']);
        }
    });

    it('is named by one file only', () => {
        const naming = scripts('resources/js').filter(
            (file) =>
                !/\.test\.tsx?$/.test(file) &&
                /(?:from|import\()\s*'pdfjs-dist/.test(read(file)),
        );

        expect(naming).toEqual(['resources/js/lib/pdf-pages.ts']);
    });
});

describe('how a PDF is opened', () => {
    const options = pdfOptions(new Uint8Array([1]));

    it('has no forms engine, stops at errors and caps a picture', () => {
        expect(options).toMatchObject({
            enableXfa: false,
            stopAtErrors: true,
            maxImageSize: MAX_IMAGE_PIXELS,
            cMapPacked: true,
        });
        // An A4 page scanned at 600 dots an inch still fits.
        expect(MAX_IMAGE_PIXELS).toBeGreaterThan(4960 * 7016);
    });

    it('reads its four folders from the address of our own script', () => {
        const own = new URL(import.meta.url).origin;

        for (const [url, folder] of [
            [options.cMapUrl, 'cmaps'],
            [options.standardFontDataUrl, 'standard_fonts'],
            [options.wasmUrl, 'wasm'],
            [options.iccUrl, 'iccs'],
        ]) {
            expect(new URL(url!).origin).toBe(own);
            expect(url!.endsWith(`/${PDFJS_FOLDER}${folder}/`)).toBe(true);
        }
    });

    it('cannot carry an option this version does not know', () => {
        const dead: DocumentInitParameters = {
            // @ts-expect-error gone since the version that took eval out; it would be ignored in silence
            isEvalSupported: false,
        };

        expect(dead).toBeDefined();
        expect(options).not.toHaveProperty('isEvalSupported');
    });
});

describe('the files beside it', () => {
    const files = pdfjsFiles(root);

    it('are all there: worker, letter tables, fonts, decoders, colour profile, licences', () => {
        for (const name of [
            PDFJS_WORKER,
            'LICENSE',
            'cmaps/UniJIS-UTF16-H.bcmap',
            'standard_fonts/LiberationSans-Regular.ttf',
            'standard_fonts/FoxitSymbol.pfb',
            'standard_fonts/LICENSE_LIBERATION',
            'wasm/jbig2.wasm',
            'wasm/openjpeg.wasm',
            'wasm/qcms_bg.wasm',
            'iccs/CGATS001Compat-v2-micro.icc',
        ]) {
            expect(files.has(name), name).toBe(true);
        }
        expect([...files.values()].filter((file) => !existsSync(file))).toEqual(
            [],
        );
    });

    it('leave the engine that runs scripts of a PDF behind', () => {
        const engine = readdirSync(
            join(root, 'node_modules/pdfjs-dist/wasm'),
        ).filter((name) => /quickjs/i.test(name));

        expect(engine.length).toBeGreaterThan(0);
        expect(
            [...files.values()]
                .map((file) => relative(root, file))
                .filter((file) => /quickjs|sandbox/i.test(file)),
        ).toEqual([]);
    });
});
