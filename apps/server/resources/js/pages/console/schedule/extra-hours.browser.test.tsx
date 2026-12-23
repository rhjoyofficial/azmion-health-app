// The form of extra hours of a doctor with two specialities, in a real browser on a phone: every field can be reached, the
// main button is in view, the axe rules pass, and a picture of each look is written for the eyes.
import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import {
    expectNoAxeViolationsAll,
    kitCommands,
} from '@/kit/test/browser-setup';
import { expectFits } from '@/kit/test/browser-shots';
import {
    CARDIOLOGY,
    SCHEDULE_ACTIONS,
    fullPlan,
} from '@/kit/test/schedule-fixtures';
import Schedule from './index';

describe.each(combinations)('$theme, $locale', (combo) => {
    it('extra hours with a speciality at 390', async () => {
        await page.viewport(390, 900);
        await renderKitPage(
            <Schedule
                consentDueUrl={null}
                plan={fullPlan()}
                actions={SCHEDULE_ACTIONS}
            />,
            {
                ...combo,
                url: '/console/schedule',
                props: {
                    auth: {
                        user: { id: 'u1', name: 'Morium Khatun' },
                        permissions: [],
                    },
                },
            },
        );
        await userEvent.click(
            screen
                .getAllByRole('button')
                .find((button) =>
                    /^(Add|যোগ করুন)$/.test(button.textContent ?? ''),
                )!,
        );
        const dialog = await screen.findByRole('dialog');
        const [kind] = within(dialog).getAllByRole('combobox');
        await userEvent.selectOptions(kind!, 'extra_hours');
        const speciality = within(dialog).getAllByRole('combobox').at(-1)!;
        await userEvent.selectOptions(speciality, CARDIOLOGY.id);
        speciality.scrollIntoView({ block: 'center' });

        expect(speciality).toHaveDisplayValue(CARDIOLOGY.name[combo.locale]);
        const submit = dialog
            .querySelector('button[type="submit"]')!
            .getBoundingClientRect();
        expect(submit.bottom).toBeLessThanOrEqual(window.innerHeight);
        expect(speciality.getBoundingClientRect().bottom).toBeLessThanOrEqual(
            submit.top,
        );
        expectFits(390);
        await expectNoAxeViolationsAll();
        const png = await page.screenshot({ base64: true, save: false });
        const look = `${combo.locale}${combo.theme === 'dark' ? '-night' : ''}`;
        await kitCommands.writeEvidence(
            `DC-17-extra-hours-${look}-390.png`,
            png,
            'base64',
        );
    });
});
