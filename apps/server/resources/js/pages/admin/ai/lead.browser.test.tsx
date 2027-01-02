// The two pages of the medical lead about the AI (plan-WP-20, 20b) in a real browser: the numbers of the changes, and one consult that was
// opened by a complaint, everything in it open.
import { screen } from '@testing-library/react';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import type * as Json from '@/kit/admin/request-json';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot, tooSmall } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import { viewer } from '@/kit/test/every-look';
import { workAi } from '@/kit/test/work-samples';
import AiChanges from './changes';
import AiOfConsult from './consult';
import { aiChanges } from './samples';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', async (original) => ({
    ...(await original<typeof Json>()),
    requestJson,
}));

type Locale = 'bn' | 'en';
const talk = ['doctor', 'patient'].map((speaker, at) => ({
    id: speaker,
    speaker,
    atMs: 61_000 * (at + 1),
    text: 'কাল থেকে পেটে ব্যথা, a sentence of the call that is long enough to go over two lines on a phone',
}));

async function openConsult(locale: Locale) {
    await userEvent.type(
        screen.getByRole('textbox'),
        'A complaint about this consult',
    );
    await userEvent.click(
        screen.getByRole('button', {
            name: w(locale, 'admin_ai.consult.open'),
        }),
    );
    await screen.findAllByText(talk[0]!.text);
    for (const button of screen.getAllByRole('button', {
        name: w(locale, 'ai.work.open'),
    })) {
        await userEvent.click(button);
    }
}

const pages: [
    string,
    string,
    ReactElement,
    (locale: Locale) => Promise<void>,
][] = [
    [
        'changes',
        '/admin/ai/changes',
        <AiChanges key="changes" {...aiChanges} />,
        async () => undefined,
    ],
    [
        'consult',
        '/admin/consults/c1/ai',
        <AiOfConsult
            key="consult"
            openUrl="/admin/consults/c1/ai"
            reasonMinChars={10}
            case={{ kind: 'complaint', id: 'k1' }}
        />,
        openConsult,
    ],
];

beforeEach(() => {
    requestJson.mockResolvedValue({
        ok: true,
        status: 200,
        data: {
            ai: { ...workAi, mayDecide: false },
            talk: { practice: true, data: talk, nextCursor: null },
        },
    });
});

describe.each(pages)('the lead, %s', (name, url, node, open) => {
    it.each(
        combinations.flatMap((look) =>
            [360, 1440].map((width) => ({ ...look, width })),
        ),
    )('$theme, $locale, $width', async ({ theme, locale, width }) => {
        await page.viewport(width, 900);
        await renderKitPage(node, { theme, locale, url, props: viewer });
        await open(locale);

        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W20-lead-${name}-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });

    it.each(['bn', 'en'] as const)(
        'fits 360 with text of 130 %%, targets for a finger, %s',
        async (locale) => {
            await page.viewport(360, 800);
            await renderKitPage(node, {
                locale,
                url,
                props: viewer,
                largeText: true,
            });
            await open(locale);

            expectFits(360);
            expect(tooSmall()).toEqual([]);
        },
    );
});
