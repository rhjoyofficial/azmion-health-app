// Vite plugin: serves the files pdf.js reads from our own address, in dev and tests from the package
// and in the build as copies (plan-WP-18 decision 7). Nothing is ever asked from another server.
import { readdirSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import type { Plugin } from 'vite-plus';
import {
    PDFJS_FOLDER,
    PDFJS_RESOURCES,
    PDFJS_WORKER,
} from '../lib/pdf-files';

/** Runs the scripts inside a PDF. We only draw, so it never reaches our server. */
const SCRIPT_ENGINE = /quickjs/i;

const TYPES: Record<string, string> = {
    js: 'text/javascript',
    wasm: 'application/wasm',
};

/** Path under PDFJS_FOLDER => file of the package. */
export function pdfjsFiles(root = process.cwd()): Map<string, string> {
    const home = resolve(root, 'node_modules/pdfjs-dist');
    const files = new Map([
        // Named .js: many web servers do not know .mjs and send it with a type no browser runs.
        [PDFJS_WORKER, join(home, 'legacy/build/pdf.worker.min.mjs')],
        ['LICENSE', join(home, 'LICENSE')],
    ]);

    for (const folder of PDFJS_RESOURCES) {
        for (const name of readdirSync(join(home, folder))) {
            if (!SCRIPT_ENGINE.test(name)) {
                files.set(`${folder}/${name}`, join(home, folder, name));
            }
        }
    }

    return files;
}

export function servePdfjsFiles(): Plugin {
    return {
        name: 'dorodi:pdfjs-files',
        configureServer(server) {
            const files = pdfjsFiles(server.config.root);

            server.middlewares.use((request, response, next) => {
                const path = (request.url ?? '').split('?')[0]!;
                const at = path.indexOf(`/${PDFJS_FOLDER}`);
                // Looked up by name, never opened as a path of the request.
                const file =
                    at === -1
                        ? undefined
                        : files.get(path.slice(at + 1 + PDFJS_FOLDER.length));

                if (!file) {
                    return next();
                }

                response.setHeader(
                    'Content-Type',
                    TYPES[path.split('.').pop()!] ?? 'application/octet-stream',
                );
                response.setHeader('Access-Control-Allow-Origin', '*');
                response.end(readFileSync(file));
            });
        },
        generateBundle() {
            for (const [name, file] of pdfjsFiles()) {
                this.emitFile({
                    type: 'asset',
                    fileName: `${PDFJS_FOLDER}${name}`,
                    source: readFileSync(file),
                });
            }
        },
    };
}
