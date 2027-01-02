// The proposals of the AI in the workspace (plan-WP-20, 20b) in a real browser, every one of them open: nothing wider than a phone, axe with
// the real colours, targets for a finger, and a picture of each to look at.
import { screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import type * as Json from '@/kit/admin/request-json';
import { besideAnswer, doctorPage } from '@/kit/call/samples';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot, tooSmall } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import { viewer } from '@/kit/test/every-look';
import { history, workAi, workPage } from '@/kit/test/work-samples';
import Workspace from './consult';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', async (original) => ({
    ...(await original<typeof Json>()),
    requestJson,
}));
vi.mock('@/kit/call/live', () => ({ default: () => null }));
vi.mock('@/lib/echo', () => ({ useEcho: () => undefined }));

const url = '/console/consults/c1/work';
const node = (
    <Workspace
        {...workPage}
        consult={{
            ...workPage.consult,
            status: 'ended',
            urls: { ...workPage.consult.urls, ai: `${url}/ai` },
        }}
        call={null}
    />
);

beforeEach(() => {
    const answer = (data: unknown) => ({ ok: true, status: 200, data });
    requestJson.mockImplementation(async (asked: string) =>
        asked === `${url}/ai`
            ? answer(workAi)
            : asked === workPage.consult.urls.history
              ? answer(history)
              : asked.endsWith('/state')
                ? answer(doctorPage.state)
                : (besideAnswer(asked) ??
                  answer({ ...workPage.notes, state: doctorPage.state })),
    );
});

/** On a phone one part of the workspace stands at a time; on a wide page both are there at once. */
const LOOK_AT = [
    [360, 'notes', 'Pain under the ribs'],
    [360, 'prescription', 'Sample Stop'],
    [1440, 'both', 'Pain under the ribs'],
] as const;
type Part = (typeof LOOK_AT)[number][1];

async function openAll(locale: 'bn' | 'en', part: Part, words: string) {
    if (part !== 'both') {
        await userEvent.click(
            screen.getByRole('button', {
                name: w(locale, `work_page.part.${part}`),
            }),
        );
    }
    const name = w(locale, 'ai.work.open');
    await waitFor(() =>
        expect(screen.getAllByRole('button', { name }).length).toBeGreaterThan(
            0,
        ),
    );
    for (const button of screen.getAllByRole('button', { name })) {
        await userEvent.click(button);
    }
    expect(screen.getByText(words)).toBeVisible();
}

describe.each(LOOK_AT)('the proposals, %i, %s', (width, part, words) => {
    it.each(combinations)('$theme, $locale', async ({ theme, locale }) => {
        await page.viewport(width, 900);
        await renderKitPage(node, { theme, locale, url, props: viewer });
        await openAll(locale, part, words);

        expectFits(width);
        await expectNoAxeViolationsAll();
        await shoot(
            `W20-proposals-${part}-${width}-${locale}-${theme}.png`,
            width,
            'wp-09',
        );
    });
});

describe.each(LOOK_AT.filter(([width]) => width === 360))(
    'the proposals with text of 130 %%, %i, %s',
    (width, part, words) => {
        it.each(['bn', 'en'] as const)(
            'fit, targets for a finger, %s',
            async (locale) => {
                await page.viewport(width, 800);
                await renderKitPage(node, {
                    locale,
                    url,
                    props: viewer,
                    largeText: true,
                });
                await openAll(locale, part, words);

                expectFits(width);
                expect(tooSmall()).toEqual([]);
            },
        );
    },
);
