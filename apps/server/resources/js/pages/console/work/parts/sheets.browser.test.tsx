// The sheets of the workspace while they are OPEN, in a real browser: the form of DC-28 (plan-WP-19 decision 28) both ways, to a
// speciality and to a doctor, the templates, and an older paper. Nothing in them touches the edge of the sheet.
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import type * as Json from '@/kit/admin/request-json';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import {
    noNotes,
    referral,
    referralTargets,
    shelf,
    workPage,
} from '@/kit/test/work-samples';
import { OpenedSheet } from './opened-sheet';
import { ReferPart } from './refer';
import { NoteShelf } from './shelf';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', async (original) => ({
    ...(await original<typeof Json>()),
    requestJson,
}));

beforeEach(() => {
    requestJson.mockResolvedValue({
        ok: true,
        status: 200,
        data: referralTargets,
    });
});

const node = (
    <main className="p-4">
        <h1>Test</h1>
        <ReferPart offer={referral} onSent={() => undefined} />
    </main>
);
const looks = combinations.flatMap((look) =>
    [360, 1440].map((width) => ({ ...look, width })),
);

/** A field lower than a finger; a radio button counts with its row. The small buttons of the kit are small on purpose. */
const tooSmall = () =>
    [
        ...document.querySelectorAll<HTMLElement>(
            '[role=dialog] :is([role=radio], input:not([aria-hidden]), select, textarea)',
        ),
    ]
        .map((one) =>
            one.getAttribute('role') === 'radio'
                ? (one.parentElement ?? one)
                : one,
        )
        .filter((one) => one.getBoundingClientRect().height < 43.5)
        .map((one) => `${one.tagName} "${one.textContent?.slice(0, 30)}"`);

/** Fields, buttons and words nearer than 16 px to the left or right edge of the open sheet. */
const atTheEdge = () => {
    const sheet = document.querySelector('[role=dialog]');
    const edge = sheet!.getBoundingClientRect();

    return [
        ...sheet!.querySelectorAll<HTMLElement>(
            'p, legend, label, button, input:not([aria-hidden]), select, textarea',
        ),
    ]
        .filter((one) => {
            const { left, right, width } = one.getBoundingClientRect();

            return (
                width > 1 &&
                (left < edge.left + 15.5 || right > edge.right - 15.5)
            );
        })
        .map((one) => `${one.tagName} "${one.textContent?.slice(0, 30)}"`);
};

describe.each(['speciality', 'doctor'] as const)('to a %s', (to) => {
    it.each(looks)(
        'the open form fits and reads: $width $locale $theme',
        async ({ width, locale, theme }) => {
            const word = (key: string) => w(locale, `work_page.refer.${key}`);
            await page.viewport(width, 900);
            await renderKitPage(node, { locale, theme });
            await userEvent.click(
                page.getByRole('button', { name: word('open') }),
            );
            const form = page.getByRole('dialog');
            await expect.element(form.getByRole('combobox')).toBeVisible();

            if (to === 'doctor') {
                await userEvent.click(
                    form.getByRole('radio', { name: word('to.doctor') }),
                );
                await expect
                    .element(form.getByRole('radio', { name: /Kamal/ }))
                    .toBeVisible();
            }

            const send = form.getByRole('button', { name: word('send') });
            (send.element() as HTMLElement).scrollIntoView();
            await expect.element(send).toBeInViewport();
            expectFits(width);
            expect(tooSmall()).toEqual([]);
            expect(atTheEdge()).toEqual([]);
            await expectNoAxeViolationsAll(document.body);
            await shoot(
                `W19-refer-${to}-${width}-${locale}-${theme}.png`,
                width,
                'wp-09',
            );
        },
    );
});

it.each([360, 1440])('the templates keep off the edge, %d', async (width) => {
    requestJson.mockResolvedValue({ ok: true, status: 200, data: shelf });
    await page.viewport(width, 900);
    await renderKitPage(
        <main className="p-4">
            <h1>Test</h1>
            <NoteShelf
                input={{ ...noNotes, plan: 'Rest' }}
                onChange={() => undefined}
                urls={workPage.consult.urls}
            />
        </main>,
    );

    for (const key of ['work_shelf.open', 'work_shelf.save']) {
        await userEvent.click(page.getByRole('button', { name: w('en', key) }));
        const sheet = page.getByRole('dialog');
        await expect.element(sheet).toBeVisible();
        await expect
            .poll(
                () => document.querySelectorAll('[role=dialog] button').length,
            )
            .toBeGreaterThan(2);
        expect(atTheEdge()).toEqual([]);
        expectFits(width);
        await userEvent.keyboard('{Escape}');
        await expect.element(sheet).not.toBeInTheDocument();
    }
});

it.each([360, 1440])('an older paper keeps off the edge, %d', async (width) => {
    requestJson.mockResolvedValue({
        ok: true,
        status: 200,
        data: { title: 'Blood test', pages: [], linkMinutes: 5 },
    });
    await page.viewport(width, 900);
    await renderKitPage(
        <OpenedSheet
            opened={{ is: 'paper', title: 'Blood test', url: '/paper' }}
            onClose={() => undefined}
        />,
    );

    await expect
        .element(page.getByText(w('en', 'work_page.patient.no_pages')))
        .toBeVisible();
    expect(atTheEdge()).toEqual([]);
});
