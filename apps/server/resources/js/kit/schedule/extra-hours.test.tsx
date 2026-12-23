// Extra hours for one speciality of the doctor, and the digits of the words around a time.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type {
    PendingAction,
    RunAction,
    RunOptions,
} from '@/kit/auth/step-up-dialog';
import { renderKit } from '@/kit/test/render';
import {
    CARDIOLOGY,
    GP,
    SCHEDULE_ACTIONS,
    planException,
    weeklyPlan,
} from '@/kit/test/schedule-fixtures';
import { ExceptionList } from './exception-list';
import { ScheduleEditor } from './schedule-editor';

const sent: { action: PendingAction; options: RunOptions }[] = [];
const run: RunAction = (action, options = {}) => {
    sent.push({ action, options });
};

beforeEach(() => {
    sent.length = 0;
});

const extra = planException({
    kind: 'extra_hours',
    startsAt: '2027-01-20T12:00:00Z',
    endsAt: '2027-01-20T13:00:00Z',
    note: null,
    slotMinutes: 30,
    modes: ['audio'],
    specialityId: CARDIOLOGY.id,
});

/** The sheet with extra hours on Wednesday the 20th, 6:00 pm to 7:00 pm, ready to send. */
async function extraHours(specialities = [GP, CARDIOLOGY], isStaff = false) {
    const user = userEvent.setup();
    renderKit(
        <ScheduleEditor
            plan={weeklyPlan({ specialities })}
            actions={SCHEDULE_ACTIONS}
            isStaff={isStaff}
            run={run}
        />,
    );
    await user.click(screen.getByRole('button', { name: 'Add' }));
    const sheet = within(await screen.findByRole('dialog'));
    expect(
        sheet.queryByRole('combobox', { name: /^Speciality/ }),
    ).not.toBeInTheDocument();
    await user.selectOptions(
        sheet.getByRole('combobox', { name: /^Kind/ }),
        'extra_hours',
    );
    await user.type(
        sheet.getByRole('textbox', { name: /^Date/ }),
        '20/01/2027',
    );
    await user.type(sheet.getByRole('textbox', { name: /^Start/ }), '6:00 pm');
    await user.type(sheet.getByRole('textbox', { name: /^End/ }), '7:00 pm');

    return {
        user,
        sheet,
        send: () => user.click(sheet.getByRole('button', { name: 'Add this' })),
    };
}

describe('the speciality of extra hours', () => {
    it('stands on the main one, and sends the chosen one', async () => {
        const { user, sheet, send } = await extraHours();
        const choice = sheet.getByRole('combobox', { name: /^Speciality/ });
        expect(choice).toHaveDisplayValue('Main speciality: General physician');
        await send();
        expect(sent[0]!.action.data).toMatchObject({
            kind: 'extra_hours',
            speciality_id: null,
        });
        sent[0]!.options.onError?.({ speciality_id: 'Not one of yours.' });
        sent[0]!.options.onFinish?.();
        expect(await sheet.findByText('Not one of yours.')).toBeInTheDocument();
        expect(choice).toHaveAccessibleDescription(/Not one of yours\./);

        await user.selectOptions(choice, 'Cardiology');
        await send();
        expect(sent[1]!.action.data).toMatchObject({
            speciality_id: CARDIOLOGY.id,
        });
    });

    it('is asked of staff too', async () => {
        const { user, sheet, send } = await extraHours(undefined, true);
        await user.selectOptions(
            sheet.getByRole('combobox', { name: /^Speciality/ }),
            'Cardiology',
        );
        await user.type(
            sheet.getByRole('textbox', { name: /^Reason/ }),
            'Asked by phone',
        );
        await send();
        expect(sent[0]!.action.data).toMatchObject({
            speciality_id: CARDIOLOGY.id,
            reason: 'Asked by phone',
        });
    });

    it('is not asked and not sent with one speciality', async () => {
        const { sheet, send } = await extraHours([GP]);
        expect(
            sheet.queryByRole('combobox', { name: /^Speciality/ }),
        ).not.toBeInTheDocument();
        await send();
        expect(sent[0]!.action.data).not.toHaveProperty('speciality_id');
    });

    it('is never sent with a day off', async () => {
        const { user, sheet, send } = await extraHours();
        await user.selectOptions(
            sheet.getByRole('combobox', { name: /^Speciality/ }),
            'Cardiology',
        );
        await user.selectOptions(
            sheet.getByRole('combobox', { name: /^Kind/ }),
            'break',
        );
        await send();
        expect(sent[0]!.action.data).toMatchObject({ kind: 'break' });
        expect(sent[0]!.action.data).not.toHaveProperty('speciality_id');
    });

    it('stands in the list when the doctor has more than one', () => {
        const list = (specialities = [GP, CARDIOLOGY]) => (
            <ExceptionList
                exceptions={[
                    extra,
                    { ...extra, id: 'e2', specialityId: null },
                    planException({ id: 'e3' }),
                ]}
                specialities={specialities}
                onRemove={vi.fn()}
            />
        );
        const { rerender } = renderKit(list());
        const rows = screen.getAllByRole('listitem');
        expect(rows[0]).toHaveTextContent('30 minutes, Audio, Cardiology');
        expect(rows[1]).toHaveTextContent(
            '30 minutes, Audio, General physician',
        );
        expect(rows[2]).not.toHaveTextContent('General physician');

        rerender(list([CARDIOLOGY]));
        expect(screen.queryByText(/Cardiology/)).not.toBeInTheDocument();
    });
});

describe('the digits of a time in the words', () => {
    it.each([
        ['bangla', '১২:০০ am', '৯:০০ am', '৫ মিনিটের', '৯:০৫ am'],
        ['latin', '12:00 am', '9:00 am', '5 মিনিটের', '9:05 am'],
    ] as const)(
        'are the %s ones of the rest of the screen',
        async (digits, midnight, sample, step, mark) => {
            const user = userEvent.setup();
            renderKit(
                <ScheduleEditor
                    plan={weeklyPlan()}
                    actions={SCHEDULE_ACTIONS}
                    run={run}
                />,
                { locale: 'bn', digits },
            );
            const monday = screen
                .getByRole('heading', { level: 3, name: 'সোমবার' })
                .closest('li')!;
            await user.click(within(monday).getByRole('button'));
            const sheet = within(await screen.findByRole('dialog'));
            const [start, end] = sheet.getAllByRole('textbox');
            const submit = screen
                .getByRole('dialog')
                .querySelector<HTMLButtonElement>('button[type="submit"]')!;

            expect(
                sheet.getByText(`রাত বারোটা পর্যন্ত হলে ${midnight} লিখুন।`),
            ).toBeInTheDocument();
            await user.click(submit);
            // Both the start and the end are asked for.
            expect(
                sheet.getAllByText(`সময় লিখুন, যেমন ${sample}।`),
            ).toHaveLength(2);
            await user.type(start!, '9:02 am');
            await user.type(end!, '10:00 am');
            await user.click(submit);
            expect(
                sheet.getByText(`সময় ${step} ধাপে দিন, যেমন ${mark}।`),
            ).toBeInTheDocument();
        },
    );
});
