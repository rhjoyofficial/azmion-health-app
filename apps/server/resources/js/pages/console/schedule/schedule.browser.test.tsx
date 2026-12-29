// DC-17 and the schedule tab of AD-12 in a real browser: bn and en, Light and Night, at 390 and 1440. Each look fits its
// width and passes every axe rule, contrast included; a picture of each is written for the eyes.
import { screen, within } from '@testing-library/react';
import type { ReactElement } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { AdminPage } from '@/kit/layouts/admin-page';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import {
    expectNoAxeViolationsAll,
    kitCommands,
} from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import { expectFitsNarrow, renderNarrow } from '@/kit/test/narrow';
import { KEPT, SCHEDULE_ACTIONS, fullPlan } from '@/kit/schedule/test-fixtures';
import ScheduleTab from '@/pages/admin/doctors/tabs/schedule';
import type { DoctorShowPageProps } from '@/types/doctors-pages';
import Schedule from './index';

async function shot(name: string, width: number, isWholePage = true) {
    const height = isWholePage
        ? Math.max(844, document.documentElement.scrollHeight)
        : 900;
    await page.viewport(width, height);
    const png = await page.screenshot({ base64: true, save: false });
    await kitCommands.writeEvidence(`${name}-${width}.png`, png, 'base64');
}

/** The button that sends the form of a sheet can be seen and touched without scrolling. */
function expectSubmitInView() {
    const button = screen
        .getByRole('dialog')
        .querySelector('button[type="submit"]')!;
    const { left, top, width, height } = button.getBoundingClientRect();
    const hit = document.elementFromPoint(left + width / 2, top + height / 2);
    expect(top + height).toBeLessThanOrEqual(window.innerHeight);
    expect(hit !== null && button.contains(hit)).toBe(true);
}

const doctorPage = (
    <Schedule
        consentDueUrl="/console/consent"
        plan={fullPlan()}
        actions={SCHEDULE_ACTIONS}
    />
);

const staffTab = (
    <AdminPage title="Dr. Sample">
        <ScheduleTab
            data={{
                plan: fullPlan(),
                actions: {
                    save: '/admin/doctors/d1/schedule',
                    addException: '/admin/doctors/d1/schedule/exceptions',
                },
            }}
            page={{} as DoctorShowPageProps}
        />
    </AdminPage>
);

const screens: [string, ReactElement, string][] = [
    ['DC-17', doctorPage, '/console/schedule'],
    ['AD-12-schedule', staffTab, '/admin/doctors/d1'],
];

describe.each(combinations)('$theme, $locale', (combo) => {
    const props = {
        auth: { user: { id: 'u1', name: 'Morium Khatun' }, permissions: [] },
    };
    const look = `${combo.locale}${combo.theme === 'dark' ? '-night' : ''}`;

    it.each(screens)('%s at 390 and 1440', async (name, element, url) => {
        for (const width of [390, 1440]) {
            await page.viewport(width, 900);
            const view = await renderKitPage(element, { ...combo, url, props });
            expectFits(width);
            await expectNoAxeViolationsAll();
            await shot(`${name}-${look}`, width);
            view.unmount();
        }
    });

    it('the sheets and the question before a save at 390', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(
                async () =>
                    new Response(
                        JSON.stringify({
                            timesAdded: 14,
                            timesRemoved: 6,
                            keptConsults: KEPT,
                        }),
                    ),
            ),
        );
        await page.viewport(390, 900);
        await renderKitPage(doctorPage, {
            ...combo,
            url: '/console/schedule',
            props,
        });
        const monday = screen
            .getAllByRole('heading', { level: 3 })[2]!
            .closest('li')!;
        await userEvent.click(within(monday).getByRole('button'));
        const block = within(await screen.findByRole('dialog'));
        const [start, end] = block.getAllByRole('textbox');
        await userEvent.fill(start!, '4:00 pm');
        await userEvent.fill(end!, '6:00 pm');
        expectSubmitInView();
        await expectNoAxeViolationsAll();
        await shot(`DC-17-block-${look}`, 390, false);
        await userEvent.keyboard('{Enter}');
        await expect.poll(() => screen.queryByRole('dialog')).toBeNull();

        const save = screen
            .getAllByRole('button')
            .find((button) =>
                /Check and save|দেখে সেভ করুন/.test(button.textContent ?? ''),
            )!;
        await userEvent.click(save);
        await screen.findByRole('alertdialog');
        expectFits(390);
        await expectNoAxeViolationsAll();
        await shot(`DC-17-save-${look}`, 390, false);
        vi.unstubAllGlobals();
    });

    it('the form of a day off at 390', async () => {
        await page.viewport(390, 900);
        await renderKitPage(doctorPage, {
            ...combo,
            url: '/console/schedule',
            props,
        });
        const open = screen
            .getAllByRole('button')
            .find((button) =>
                /^(Add|যোগ করুন)$/.test(button.textContent ?? ''),
            )!;
        await userEvent.click(open);
        await screen.findByRole('dialog');
        expectSubmitInView();
        await expectNoAxeViolationsAll();
        await shot(`DC-17-days-off-${look}`, 390, false);
    });
});

describe.each(['bn', 'en'] as const)(
    '360 wide with large text, %s',
    (locale) => {
        it.each(screens)('%s', async (_name, element, url) => {
            await renderNarrow(element, { locale, url });
            await expectFitsNarrow();
        });
    },
);
