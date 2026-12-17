// R16 (verifier round 1, MEDIUM 1): every gallery section, the five layout pages and the error pages
// in Light and Night, Bangla and English, through axe-core in a real browser with the colour
// contrast rule ON. A Night pair that fails is a token to fix, never a rule to switch off.
import { describe, it } from 'vite-plus/test';
import { renderKitPage, combinations } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import ErrorPage from '@/pages/error';
import UiKit from './ui-kit';
import AdminLayoutDemo from './ui-kit/layouts/admin';
import ConsoleLayoutDemo from './ui-kit/layouts/console';
import LiteLayoutDemo from './ui-kit/layouts/lite';
import PatientLayoutDemo from './ui-kit/layouts/patient';
import WebsiteLayoutDemo from './ui-kit/layouts/website';

const switches = {
    lang: null,
    theme: null,
    digits: null,
    large: null,
    low: null,
    brand: null,
};

const demoTable = {
    data: [
        {
            key: 'consult.fee_default',
            type: 'money',
            scope: 'global',
            updated_at: '2026-12-01T10:00:00Z',
        },
        {
            key: 'system.sample_mode',
            type: 'bool',
            scope: 'global',
            updated_at: '2026-12-02T10:00:00Z',
        },
    ],
    meta: { page: 1, limit: 20, total: 2, last_page: 1 },
    links: {},
};

const layouts = {
    website: WebsiteLayoutDemo,
    patient: PatientLayoutDemo,
    console: ConsoleLayoutDemo,
    admin: AdminLayoutDemo,
    lite: LiteLayoutDemo,
};

describe.each(combinations)('axe, contrast on: $theme, $locale', (combo) => {
    it('gallery, every section', async () => {
        await renderKitPage(<UiKit switches={switches} />, {
            ...combo,
            url: '/dev/ui-kit',
            props: { switches, demoTable },
        });

        await expectNoAxeViolationsAll();
    });

    it.each(Object.entries(layouts))('layout %s', async (name, Layout) => {
        await renderKitPage(<Layout state="filled" switches={switches} />, {
            ...combo,
            url: `/dev/ui-kit/layouts/${name}`,
            props: { state: 'filled', switches },
        });

        await expectNoAxeViolationsAll();
    });

    it.each([403, 404, 422, 500, 503] as const)(
        'error page %i',
        async (status) => {
            await renderKitPage(<ErrorPage status={status} />, {
                ...combo,
                url: '/missing',
                props: { status },
            });

            await expectNoAxeViolationsAll();
        },
    );
});
