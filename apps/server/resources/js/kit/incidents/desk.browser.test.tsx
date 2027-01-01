// The incidents in a real browser (AD-29, plan-WP-24): the list, one with every step open, and the one of a supervisor in the console. Nothing
// is wider than a phone of 360 with text of 130 %, axe runs with the contrast rule, targets are 44 px high.
import type { ReactElement } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { tooSmall } from '@/kit/test/browser-touch';
import AdminList from '@/pages/admin/incidents/list';
import AdminNew from '@/pages/admin/incidents/new';
import AdminOne from '@/pages/admin/incidents/one';
import ConsoleOne from '@/pages/console/incidents/one';
import { incidentList, incidentOne } from '@/kit/test/incident-samples';

const props = {
    auth: { user: { id: 'u', name: 'Lina Lead' }, permissions: [] },
};
const all = incidentOne(
    {
        investigator: 'অধ্যাপক ডা. মোহাম্মদ আব্দুল্লাহ আল মামুন',
        cause: 'Two papers lay on one desk.',
        actions: 'Each paper has a tray of its own now.',
        aidsUrl: '/admin/consults/c1/ai',
        isSelfClosed: true,
        worse: ['severe', 'death'],
    },
    {
        take: '/a',
        note: '/a',
        action: '/a',
        close: '/a',
        again: '/a',
        raise: '/a',
    },
);
const pages: Record<string, { url: string; node: ReactElement }> = {
    list: {
        url: '/admin/incidents',
        node: <AdminList {...incidentList()} />,
    },
    one: { url: '/admin/incidents/i-1', node: <AdminOne {...all} /> },
    'one-console': {
        url: '/console/incidents/i-1',
        node: <ConsoleOne {...all} />,
    },
    new: {
        url: '/admin/incidents/new',
        node: (
            <AdminNew
                consultId={null}
                kinds={['medication', 'other']}
                severities={['near_miss', 'death']}
                wordsMin={20}
                wordsMax={2000}
                saveUrl="/admin/incidents"
                reports={[
                    {
                        number: 'IN-2027-000003',
                        kind: 'communication',
                        severity: 'near_miss',
                        createdAt: '2027-01-14T05:00:00Z',
                        words: 'The call began twenty minutes late.',
                    },
                ]}
            />
        ),
    },
};

describe.each(Object.entries(pages))(
    'incidents, %s',
    (_name, { url, node }) => {
        it.each(combinations)('$theme, $locale', async ({ theme, locale }) => {
            await page.viewport(1440, 900);
            await renderKitPage(node, { theme, locale, url, props });
            expectFits(1440);
            await expectNoAxeViolationsAll();
        });

        it.each(['bn', 'en'] as const)(
            '%s: fits 360 with large text (130), targets for a finger',
            async (locale) => {
                await page.viewport(360, 800);
                await renderKitPage(node, {
                    locale,
                    url,
                    props,
                    largeText: true,
                });
                expectFits(360);
                expect(tooSmall()).toEqual([]);
            },
        );
    },
);
