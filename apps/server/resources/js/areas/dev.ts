// The pages for developers (work-areas.ts loads this list). They show parts of every area, so they have every word file.
import type { Messages } from '@/kit/i18n/i18n';
import { createMessageLoader } from '@/kit/i18n/messages';
import type { PageModule } from '@/work-areas';

// R11: the gallery ships only in a build made with VITE_DEV_UI_KIT=true. The message log (AD-61, plan-WP-07 R22) and the
// practice bank ship in every build: their routes exist only on a developer PC in sample mode.
export const pages: Record<string, () => Promise<PageModule>> = {
    ...import.meta.glob<PageModule>([
        '../pages/dev/**/*.tsx',
        '!../pages/dev/**/*.test.tsx',
        '!../pages/dev/ui-kit.tsx',
        '!../pages/dev/ui-kit/**',
    ]),
    ...(import.meta.env.VITE_DEV_UI_KIT === 'true'
        ? import.meta.glob<PageModule>([
              '../pages/dev/**/*.tsx',
              '!../pages/dev/**/*.test.tsx',
          ])
        : {}),
};

/** Every word file but those of the website, which kit/i18n/messages.ts has; the second list is for the retry only (`&dev`: see patient.ts). */
export const loadWords = createMessageLoader(
    // Not `accounts_deletion`: words the server sends to staff as text (CR-28); no page looks them up.
    import.meta.glob<{ default: Messages }>([
        '../../../lang/json/*/*.json',
        '!../../../lang/json/{site-words.json}/*.json',
        '!../../../lang/json/accounts_deletion/*.json',
    ]),
    import.meta.glob<string>(
        [
            '../../../lang/json/*/*.json',
            '!../../../lang/json/{site-words.json}/*.json',
            '!../../../lang/json/accounts_deletion/*.json',
        ],
        {
            query: '?url&dev',
            import: 'default',
            eager: true,
        },
    ),
);
