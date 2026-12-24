// Before `pnpm test:browser`: a production build WITH the dev gallery (the patient-web layout page
// lives there) into node_modules/.cache, for the page-weight test. public/build is not touched.
import { execSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { join } from 'node:path';
import { pageWeightBuildDir } from './browser-commands';

export default function setup(): void {
    // Local re-runs while writing a test: PAGE_WEIGHT_REUSE=1 keeps the last build.
    if (
        process.env.PAGE_WEIGHT_REUSE === '1' &&
        existsSync(join(pageWeightBuildDir, 'manifest.json'))
    ) {
        return;
    }

    const env: NodeJS.ProcessEnv = {
        ...process.env,
        VITE_DEV_UI_KIT: 'true',
        // Vitest says `test`, and with that the build carries the React of a developer, 60 kB more than a visitor gets.
        NODE_ENV: 'production',
    };

    // vite.config.ts drops the Laravel plugins when VITEST is set.
    for (const name of Object.keys(env)) {
        if (name === 'VITEST' || name.startsWith('VITEST_')) {
            delete env[name];
        }
    }

    // One fixed command line (the folder is ours, no input from outside).
    execSync(
        `pnpm exec vp build --outDir "${pageWeightBuildDir}" --emptyOutDir`,
        { env, stdio: 'ignore' },
    );
}
