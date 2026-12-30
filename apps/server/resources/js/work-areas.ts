// The pages and the words of every area but the website, as one file of the build (NFR-03). A visitor of the website never needs
// these lists, and they grow with every work package. app.tsx and kit/i18n/messages.ts ask for this file (lib/other-areas.ts) when
// a page of another area is on its way; the server names it in the head of such a page (Core\Ui\EarlyFiles), so there it
// comes together with the scripts and not after them.
import type { ComponentType } from 'react';
import type { Messages } from '@/kit/i18n/i18n';
import { createMessageLoader } from '@/kit/i18n/messages';

export { surfaceLoads } from '@/kit/i18n/surfaces';

export type PageModule = { default: ComponentType };

// R11: the dev gallery pages ship only in a build made with VITE_DEV_UI_KIT=true. The message log
// (AD-61, plan-WP-07 R22) ships in every build: its route exists only on a developer PC in sample mode.
export const workPages: Record<string, () => Promise<PageModule>> = {
    ...import.meta.glob<PageModule>([
        './pages/**/*.tsx',
        '!./pages/**/*.test.tsx',
        // These two app.tsx has.
        '!./pages/website/**',
        '!./pages/error.tsx',
        // Parts of a page, never a page the server names (app-pages.test.ts).
        '!./pages/**/parts.tsx',
        '!./pages/**/parts/**',
        '!./pages/**/cards/**',
        '!./pages/**/tabs/**',
        '!./pages/admin/bookings/{ask-refund,no-show}.tsx',
        '!./pages/admin/doctors/{credential-judge,marks}.tsx',
        '!./pages/admin/message-texts/{our-name,text-side,use-text-write}.tsx',
        '!./pages/admin/money/{account-lines,left-account,left-doctors,left-shares,night,payout-parts,request,state-filter,wallet}.tsx',
        '!./pages/admin/reviews/counts.tsx',
        '!./pages/admin/roster/{sheets,shift-card,swap-requests}.tsx',
        '!./pages/admin/specialities/entry-sheet.tsx',
        '!./pages/console/shifts/{swap-answer,swap-request}.tsx',
        '!./pages/console/videos/website-card.tsx',
        '!./pages/patient/videos/report-video.tsx',
        '!./pages/dev/ui-kit.tsx',
        '!./pages/dev/ui-kit/**',
    ]),
    ...(import.meta.env.VITE_DEV_UI_KIT === 'true'
        ? import.meta.glob<PageModule>([
              './pages/dev/**/*.tsx',
              '!./pages/dev/**/*.test.tsx',
          ])
        : {}),
};

/**
 * Every word file but those of the website, which kit/i18n/messages.ts has (`{site-words.json}`: see there). Which of them an area
 * loads says kit/i18n/surfaces.ts.
 */
export const loadWorkMessages = createMessageLoader(
    // Not `accounts_deletion`: words the server sends to staff as text (CR-28); no page looks them up.
    import.meta.glob<{ default: Messages }>([
        '../../lang/json/*/*.json',
        '!../../lang/json/{site-words.json}/*.json',
        '!../../lang/json/accounts_deletion/*.json',
    ]),
    // The built file URLs, for the retry only (a few short strings, no file is fetched up front).
    import.meta.glob<string>(
        [
            '../../lang/json/*/*.json',
            '!../../lang/json/{site-words.json}/*.json',
            '!../../lang/json/accounts_deletion/*.json',
        ],
        {
            query: '?url',
            import: 'default',
            eager: true,
        },
    ),
);
