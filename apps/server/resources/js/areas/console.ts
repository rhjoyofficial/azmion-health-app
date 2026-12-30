// The pages of a doctor and their words (work-areas.ts loads this list).
import type { Messages } from '@/kit/i18n/i18n';
import { createMessageLoader } from '@/kit/i18n/messages';
import type { PageModule } from '@/work-areas';

export const pages = import.meta.glob<PageModule>([
    '../pages/console/**/*.tsx',
    '../pages/shared/**/console*.tsx',
    '!../pages/**/*.test.tsx',
    // Parts of a page, never a page the server names (app-pages.test.ts).
    '!../pages/**/parts.tsx',
    '!../pages/**/parts/**',
    '!../pages/**/cards/**',
    '!../pages/**/tabs/**',
    '!../pages/console/shifts/{swap-answer,swap-request}.tsx',
    '!../pages/console/videos/website-card.tsx',
]);

/**
 * The word files of this area (`{console.words}`: the build writes the names from kit/i18n/surfaces.ts here, see vite.config.ts), and
 * their built addresses, for the retry only. `&console`: else the build puts an address of two areas into a file of its own.
 */
export const loadWords = createMessageLoader(
    import.meta.glob<{ default: Messages }>(
        '../../../lang/json/{console.words}/*.json',
    ),
    import.meta.glob<string>('../../../lang/json/{console.words}/*.json', {
        query: '?url&console',
        import: 'default',
        eager: true,
    }),
);
