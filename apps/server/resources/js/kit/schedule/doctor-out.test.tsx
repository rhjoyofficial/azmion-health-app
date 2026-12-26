// What becomes of a booked consult outside the hours depends on the cause (plan-WP-12 decision 31, WALK-W12A finding 4). After a
// changed plan nothing changes for the patient. After days off, a block or a suspension the patient has been told that the doctor
// cannot come, and the office reads the same.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { expect, it } from 'vite-plus/test';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { ScheduleEditor } from './schedule-editor';
import { SlotPreview } from './slot-preview';
import { KEPT, SCHEDULE_ACTIONS, weeklyPlan } from './test-fixtures';

const [first, second] = [
    '17/01/2027, 9:00 am to 9:15 am, booked',
    '17/01/2027, 9:15 am to 9:30 am, being booked',
];
const out = [{ ...KEPT[0], cannotCome: true }, KEPT[1]];
const listUnder = (words: string) =>
    within(
        screen.getByText(words).nextElementSibling as HTMLElement,
    ).getAllByRole('listitem');

it('tells the office by the cause what the patient was told', async () => {
    const { container } = renderKit(
        <ScheduleEditor
            plan={weeklyPlan({ keptConsults: out })}
            actions={SCHEDULE_ACTIONS}
            isStaff
        />,
    );

    expect(
        listUnder(w('en', 'schedule.kept.out')).map((one) => one.textContent),
    ).toEqual([first]);
    expect(
        listUnder(w('en', 'schedule.kept.note')).map((one) => one.textContent),
    ).toEqual([second]);
    await expectNoAxeViolations(container);
});

it('says nothing of "no change" when every doctor is out, and nothing of an absence after a changed plan', () => {
    const { rerender } = renderKit(
        <SlotPreview
            answer={{
                timesAdded: 0,
                timesRemoved: 1,
                keptConsults: out.slice(0, 1),
            }}
        />,
    );
    expect(screen.queryByText(w('en', 'schedule.kept.note'))).toBeNull();
    expect(screen.getByText(w('en', 'schedule.kept.out_own'))).toBeVisible();

    rerender(
        <SlotPreview
            answer={{ timesAdded: 0, timesRemoved: 1, keptConsults: KEPT }}
        />,
    );
    expect(screen.getByText(w('en', 'schedule.kept.note'))).toBeVisible();
    expect(screen.queryByText(w('en', 'schedule.kept.out_own'))).toBeNull();
});

it.each([
    [true, 'blocked', 'schedule.exceptions.add_out'],
    [true, 'leave', 'schedule.exceptions.add_out'],
    [true, 'break', 'schedule.exceptions.add_description'],
    [false, 'leave', 'schedule.exceptions.add_out_own'],
    [false, 'extra_hours', 'schedule.exceptions.add_description'],
])('before it is added: staff %s, %s', async (isStaff, kind, words) => {
    const user = userEvent.setup();
    renderKit(
        <ScheduleEditor
            plan={weeklyPlan()}
            actions={SCHEDULE_ACTIONS}
            isStaff={isStaff}
        />,
    );
    await user.click(
        screen.getByRole('button', {
            name: w('en', 'schedule.exceptions.add'),
        }),
    );
    const sheet = await screen.findByRole('dialog');
    await user.selectOptions(
        within(sheet).getByRole('combobox', {
            name: like('en', 'schedule.field.kind'),
        }),
        kind,
    );

    expect(within(sheet).getByText(w('en', words))).toBeVisible();
});

it.each(['en', 'bn'] as const)(
    'names the list where the office finds them, %s',
    (locale) => {
        for (const key of [
            'schedule.kept.out',
            'schedule.exceptions.add_out',
            'doctors_admin.status.suspend.body',
        ]) {
            expect(w(locale, key)).toContain(
                w(locale, 'booking_office.view.calls'),
            );
        }
    },
);
