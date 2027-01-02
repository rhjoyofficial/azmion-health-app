// The pages of the office and their words (work-areas.ts loads this list).
import type { Messages } from '@/kit/i18n/i18n';
import { createMessageLoader } from '@/kit/i18n/messages';
import type { PageModule } from '@/work-areas';

export const pages = import.meta.glob<PageModule>([
    '../pages/admin/**/*.tsx',
    '../pages/shared/**/admin*.tsx',
    '!../pages/**/*.test.tsx',
    // Parts of a page, never a page the server names (app-pages.test.ts).
    '!../pages/**/parts.tsx',
    '!../pages/**/parts/**',
    '!../pages/**/cards/**',
    '!../pages/**/tabs/**',
    '!../pages/admin/home-work.tsx',
    '!../pages/admin/bookings/{ask-refund,no-show}.tsx',
    '!../pages/admin/doctors/{credential-judge,marks}.tsx',
    '!../pages/admin/message-texts/{our-name,text-side,use-text-write}.tsx',
    '!../pages/admin/money/{account-lines,bank-list,left-account,left-doctors,left-shares,night,payout-parts,request,state-filter,wallet}.tsx',
    '!../pages/admin/reviews/counts.tsx',
    '!../pages/admin/roster/{sheets,shift-card,swap-requests}.tsx',
    '!../pages/admin/specialities/entry-sheet.tsx',
]);

/**
 * The word files of this area (`{admin.words}`: the build writes the names from kit/i18n/surfaces.ts here, see vite.config.ts), and
 * their built addresses, for the retry only. `&admin`: else the build puts an address of two areas into a file of its own.
 */
export const loadWords = createMessageLoader(
    import.meta.glob<{ default: Messages }>(
        '../../../lang/json/{admin.words}/*.json',
    ),
    import.meta.glob<string>('../../../lang/json/{admin.words}/*.json', {
        query: '?url&admin',
        import: 'default',
        eager: true,
    }),
);
