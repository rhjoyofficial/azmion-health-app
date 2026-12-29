// The editor of a weekly plan, for the doctor and for staff. The rule that matters most: the values, what they are compared
// with and the version are one snapshot, so a save can never carry a newer version than the values it was made from.
import type { Page } from '@inertiajs/core';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import type {
    PendingAction,
    RunAction,
    RunOptions,
} from '@/kit/auth/step-up-dialog';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import {
    CARDIOLOGY,
    GP,
    KEPT,
    SCHEDULE_ACTIONS,
    planBlock,
    planException,
    weeklyPlan,
} from '@/kit/schedule/test-fixtures';
import { ScheduleEditor } from './schedule-editor';

const sent: { action: PendingAction; options: RunOptions }[] = [];
const run: RunAction = (action, options = {}) => {
    sent.push({ action, options });
};

function previewAnswers(status: number, body: unknown) {
    const mock = vi.fn(
        async (_url: string, _init?: RequestInit) =>
            new Response(JSON.stringify(body), { status }),
    );
    vi.stubGlobal('fetch', mock);

    return mock;
}

function doctorEditor(plan = weeklyPlan()) {
    return <ScheduleEditor plan={plan} actions={SCHEDULE_ACTIONS} run={run} />;
}

const day = (name: string) =>
    screen.getByRole('heading', { level: 3, name }).closest('li')!;
const saveButton = () => screen.getByRole('button', { name: 'Check and save' });

/** Takes the Tuesday block away: the smallest change of the plan. */
async function dropTuesday(user: ReturnType<typeof userEvent.setup>) {
    await user.click(
        within(day('Tuesday')).getByRole('button', { name: /^Change: / }),
    );
    await user.click(screen.getByRole('button', { name: 'Remove this time' }));
}

async function confirmSave(user: ReturnType<typeof userEvent.setup>) {
    await user.click(saveButton());
    await user.click(
        within(await screen.findByRole('alertdialog')).getByRole('button', {
            name: 'Save schedule',
        }),
    );
}

beforeEach(() => {
    sent.length = 0;
    previewAnswers(200, { timesAdded: 0, timesRemoved: 5, keptConsults: KEPT });
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('the week', () => {
    it('shows the blocks of today, midnight as the end of the day', () => {
        renderKit(doctorEditor());

        expect(day('Sunday')).toHaveTextContent('9:00 am to 11:00 am');
        expect(day('Sunday')).toHaveTextContent('5:00 pm to 12:00 am');
        expect(day('Sunday')).toHaveTextContent('28 consults of 15 minutes');
        expect(day('Friday')).toHaveTextContent('No hours');
        expect(saveButton()).toBeDisabled();
    });

    it('adds one time to several days, and refuses one that lies over another', async () => {
        const user = userEvent.setup();
        renderKit(doctorEditor());
        await user.click(
            screen.getByRole('button', { name: 'Add time on Sunday' }),
        );
        await user.click(screen.getByRole('button', { name: 'Thursday' }));
        await user.type(
            screen.getByRole('textbox', { name: /^Start/ }),
            '10:00',
        );
        await user.type(screen.getByRole('textbox', { name: /^End/ }), '12:00');
        await user.click(screen.getByRole('button', { name: 'Add time' }));
        expect(
            screen.getByText(
                'Sunday: Two times of the same day lie over each other.',
            ),
        ).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Sunday' }));
        await user.click(screen.getByRole('button', { name: 'Add time' }));
        expect(day('Thursday')).toHaveTextContent('10:00 am to 12:00 pm');
        expect(
            screen.getByText('Your changes are not saved yet.'),
        ).toBeVisible();
        expect(saveButton()).toBeEnabled();
        expect(sent).toEqual([]);
    });

    it('keeps midnight as 24:00 when a block that ends there is changed', async () => {
        const user = userEvent.setup();
        renderKit(doctorEditor());
        await user.click(
            screen.getByRole('button', {
                name: /^Change: 5:00 pm to 12:00 am/,
            }),
        );
        expect(screen.getByRole('textbox', { name: /^End/ })).toHaveValue(
            '12:00 am',
        );
        await user.selectOptions(
            screen.getByRole('combobox', { name: /^Minutes per consult/ }),
            '30',
        );
        await user.click(screen.getByRole('button', { name: 'Done' }));
        await confirmSave(user);

        expect(sent[0]!.action.data).toMatchObject({
            blocks: [
                { weekday: 7, start: '09:00', end: '11:00', slot_minutes: 15 },
                { weekday: 7, start: '17:00', end: '24:00', slot_minutes: 30 },
                { weekday: 2 },
            ],
        });
    });

    it('asks for a speciality only when there are two', async () => {
        const user = userEvent.setup();
        renderKit(doctorEditor(weeklyPlan({ specialities: [GP, CARDIOLOGY] })));
        await user.click(
            within(day('Tuesday')).getByRole('button', { name: /^Change: / }),
        );
        await user.selectOptions(
            screen.getByRole('combobox', { name: 'Speciality' }),
            CARDIOLOGY.id,
        );
        await user.click(screen.getByRole('button', { name: 'Done' }));
        expect(day('Tuesday')).toHaveTextContent('Cardiology');
    });

    it('says that saving replaces hours that start later', async () => {
        const user = userEvent.setup();
        renderKit(
            doctorEditor(
                weeklyPlan({
                    blocks: [
                        planBlock({ validTo: '2027-01-31' }),
                        planBlock({ weekday: 1, validFrom: '2027-02-01' }),
                    ],
                }),
            ),
        );
        expect(
            screen.getByText('Other hours are set from 01/02/2027'),
        ).toBeInTheDocument();

        const from = screen.getByRole('textbox', { name: /^Starts on/ });
        await user.clear(from);
        await user.type(from, '01/02/2027');
        expect(day('Monday')).toHaveTextContent('9:00 am to 11:00 am');
        expect(day('Sunday')).toHaveTextContent('No hours');
        expect(
            screen.queryByText('Other hours are set from 01/02/2027'),
        ).not.toBeInTheDocument();
    });
});

describe('the save', () => {
    it('shows first what changes, then sends exactly that with the version', async () => {
        const fetchMock = previewAnswers(200, {
            timesAdded: 0,
            timesRemoved: 5,
            keptConsults: KEPT,
        });
        const user = userEvent.setup();
        renderKit(doctorEditor());
        await dropTuesday(user);
        await user.click(saveButton());

        const dialog = await screen.findByRole('alertdialog');
        expect(dialog).toHaveTextContent('Times taken away: 5');
        expect(dialog).toHaveTextContent(
            '17/01/2027, 9:00 am to 9:15 am, booked',
        );
        expect(sent).toEqual([]);
        await user.click(
            within(dialog).getByRole('button', { name: 'Save schedule' }),
        );

        const { version, ...body } = sent[0]!.action.data!;
        expect(sent[0]!.action).toMatchObject({
            method: 'put',
            url: '/console/schedule',
        });
        expect(version).toBe(4);
        expect(body).toEqual(
            JSON.parse(fetchMock.mock.calls[0]![1]!.body as string),
        );
        expect(body.blocks).toHaveLength(2);
    });

    it('saves nothing when the check is refused or fails, and says why', async () => {
        const user = userEvent.setup();
        renderKit(doctorEditor());
        await dropTuesday(user);
        previewAnswers(422, {
            errors: { blocks: ['Extra hours lie over them.'] },
        });
        await user.click(saveButton());
        expect(
            await screen.findByText('Extra hours lie over them.'),
        ).toBeInTheDocument();

        previewAnswers(500, {});
        await user.click(saveButton());
        expect(
            await screen.findByText(
                'We could not check the changes. Please try again.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
        expect(sent).toEqual([]);
    });

    it('keeps what was typed when the server refuses the save', async () => {
        const user = userEvent.setup();
        renderKit(doctorEditor());
        await dropTuesday(user);
        await confirmSave(user);
        sent[0]!.options.onError?.({ effective_from: 'Choose another day.' });
        sent[0]!.options.onFinish?.();

        expect(
            await screen.findByText('Choose another day.'),
        ).toBeInTheDocument();
        expect(day('Tuesday')).toHaveTextContent('No hours');
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
    });

    // `run` tells nothing but the end when nobody knows, and when the page was open too long.
    it('keeps the window with the reason when nothing was decided', async () => {
        const user = userEvent.setup();
        renderKit(
            <ScheduleEditor
                plan={weeklyPlan({ exceptions: [planException()] })}
                actions={{ ...SCHEDULE_ACTIONS, preview: undefined }}
                run={run}
                isStaff
            />,
        );
        const answerIn = async (title: string, confirm: string) => {
            const dialog = await screen.findByRole('alertdialog');
            await user.type(within(dialog).getByRole('textbox'), title);
            await user.click(
                within(dialog).getByRole('button', { name: confirm }),
            );
            act(() => sent.at(-1)!.options.onFinish?.());
            expect(screen.getByDisplayValue(title)).toBeVisible();
            expect(
                within(dialog).getByRole('button', { name: confirm }),
            ).toBeEnabled();
            act(() => sent.at(-1)!.options.onError?.({ form: 'No.' }));
            expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
        };

        await dropTuesday(user);
        await user.click(saveButton());
        await answerIn('Asked by phone', 'Save schedule');
        await user.click(screen.getByRole('button', { name: /^Remove .*: / }));
        await answerIn('Wrong day', w('en', 'schedule.exceptions.remove'));
    });

    it('makes no empty box of a refusal without words', async () => {
        const user = userEvent.setup();
        renderKit(doctorEditor());
        await dropTuesday(user);
        await confirmSave(user);
        act(() => {
            sent[0]!.options.onError?.({ expired: '' });
            sent[0]!.options.onFinish?.();
        });

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });
});

describe('a page that was open too long', () => {
    it('makes no empty box of a refusal without words', async () => {
        const user = userEvent.setup();
        renderKit(doctorEditor());
        await dropTuesday(user);
        await confirmSave(user);
        act(() => {
            sent[0]!.options.onError?.({ expired: '' });
            sent[0]!.options.onFinish?.();
        });

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });
});

describe('the day the plan starts on', () => {
    const startsOn = () =>
        screen.getByRole('textbox', {
            name: like('en', 'schedule.field.effective_from'),
        });

    it.each([
        ['25/1/27', 'forms.date.format', {}],
        ['31/02/2027', 'forms.date.not_real', {}],
        ['14/01/2027', 'forms.date.before_min', { date: '15/01/2027' }],
        ['01/03/2027', 'forms.date.after_max', { date: '15/02/2027' }],
    ] as const)(
        '%s: says so, and nothing is saved from another day',
        async (typed, key, values) => {
            const user = userEvent.setup();
            renderKit(doctorEditor());
            await dropTuesday(user);
            await user.clear(startsOn());
            await user.type(startsOn(), typed);

            expect(screen.getByText(like('en', key, values))).toBeVisible();
            expect(startsOn()).toHaveAttribute('aria-invalid', 'true');
            expect(saveButton()).toBeDisabled();

            await user.clear(startsOn());
            await user.type(startsOn(), '01/02/2027');
            expect(startsOn()).not.toHaveAttribute('aria-invalid');
            await confirmSave(user);
            expect(sent[0]!.action.data).toMatchObject({
                effective_from: '2027-02-01',
            });
        },
    );

    it('an empty box is asked for, not filled in behind the back', async () => {
        const user = userEvent.setup();
        renderKit(doctorEditor());
        await dropTuesday(user);
        await user.clear(startsOn());

        expect(screen.getByText(w('en', 'forms.required'))).toBeVisible();
        expect(saveButton()).toBeDisabled();
    });

    it('a day the server moves replaces what could not be read', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(doctorEditor());
        await user.clear(startsOn());
        await user.type(startsOn(), '31/02/2027');
        rerender(
            doctorEditor(
                weeklyPlan({
                    version: 5,
                    effectiveFrom: { first: '2027-01-16', last: '2027-02-16' },
                }),
            ),
        );

        expect(startsOn()).toHaveValue('16/01/2027');
        expect(startsOn()).not.toHaveAttribute('aria-invalid');
        await dropTuesday(user);
        expect(saveButton()).toBeEnabled();
    });
});

describe('a block in a speciality that is switched off', () => {
    it('says so beside the block, and beside no other', () => {
        renderKit(
            doctorEditor(
                weeklyPlan({
                    blocks: [
                        planBlock(),
                        planBlock({ weekday: 2, specialityId: CARDIOLOGY.id }),
                    ],
                    specialities: [GP, { ...CARDIOLOGY, isActive: false }],
                }),
            ),
        );
        const words = w('en', 'schedule.block.switched_off');

        expect(day('Tuesday')).toHaveTextContent(words);
        expect(day('Sunday')).not.toHaveTextContent(words);
    });

    it('is said of the doctor on the tab of staff too', () => {
        renderKit(
            <ScheduleEditor
                plan={weeklyPlan({
                    blocks: [planBlock({ specialityId: CARDIOLOGY.id })],
                    specialities: [GP, { ...CARDIOLOGY, isActive: false }],
                })}
                actions={SCHEDULE_ACTIONS}
                isStaff
                run={run}
            />,
        );

        expect(day('Sunday')).toHaveTextContent(
            w('en', 'schedule.block.switched_off'),
        );
    });
});

describe('a newer plan from the server', () => {
    const newer = weeklyPlan({
        version: 5,
        blocks: [
            planBlock({ weekday: 1 }),
            planBlock({ weekday: 3, validFrom: '2027-02-01' }),
        ],
    });

    it('is taken over whole when nothing was changed: version and values', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(doctorEditor());
        rerender(doctorEditor(newer));

        expect(day('Monday')).toHaveTextContent('9:00 am to 11:00 am');
        expect(day('Sunday')).toHaveTextContent('No hours');
        await confirmSave(user);
        expect(sent[0]!.action.data).toMatchObject({
            version: 5,
            blocks: [{ weekday: 1 }],
        });
        expect(sent[0]!.action.data!.blocks).toHaveLength(1);
    });

    it('never lends its version to values made from the old one', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(doctorEditor());
        await dropTuesday(user);
        rerender(doctorEditor(newer));

        expect(
            screen.getByText('The schedule has changed meanwhile'),
        ).toBeInTheDocument();
        await confirmSave(user);
        expect(sent[0]!.action.data).toMatchObject({ version: 4 });

        sent[0]!.options.onError?.({ stale_write: 'Somebody was faster.' });
        sent[0]!.options.onFinish?.();
        await waitFor(() =>
            expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument(),
        );
        await user.click(
            screen.getByRole('button', { name: 'Load the new schedule' }),
        );
        expect(day('Monday')).toHaveTextContent('9:00 am to 11:00 am');
        expect(
            screen.queryByText('The schedule has changed meanwhile'),
        ).not.toBeInTheDocument();
    });

    it('with the same weekly hours only gives its version: a day off was added', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(doctorEditor());
        await dropTuesday(user);
        rerender(
            doctorEditor(
                weeklyPlan({ version: 5, exceptions: [planException()] }),
            ),
        );
        expect(day('Tuesday')).toHaveTextContent('No hours');
        await confirmSave(user);
        expect(sent[0]!.action.data).toMatchObject({ version: 5 });
        expect(sent[0]!.action.data!.blocks).toHaveLength(2);
    });

    it('that says what the form says is the answer to the own save', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(doctorEditor());
        await dropTuesday(user);
        rerender(
            doctorEditor(
                weeklyPlan({
                    version: 5,
                    blocks: weeklyPlan()
                        .blocks.slice(0, 2)
                        .map((block) => ({
                            ...block,
                            validFrom: '2027-01-15',
                        })),
                }),
            ),
        );
        expect(saveButton()).toBeDisabled();
        expect(screen.getByText('Everything is saved.')).toBeInTheDocument();
    });
});

describe('days off and other times', () => {
    async function openSheet(user: ReturnType<typeof userEvent.setup>) {
        await user.click(screen.getByRole('button', { name: 'Add' }));

        return within(screen.getByRole('dialog'));
    }

    it('sends whole days up to the end of the last one', async () => {
        const user = userEvent.setup();
        renderKit(doctorEditor());
        const sheet = await openSheet(user);
        await user.type(
            sheet.getByRole('textbox', { name: /^First day/ }),
            '20/01/2027',
        );
        await user.type(
            sheet.getByRole('textbox', { name: /^Last day/ }),
            '21/01/2027',
        );
        await user.type(
            sheet.getByRole('textbox', { name: /^Note/ }),
            ' Trip ',
        );
        await user.click(sheet.getByRole('button', { name: 'Add this' }));

        expect(sent[0]!.action).toEqual({
            method: 'post',
            url: '/console/schedule/exceptions',
            data: {
                kind: 'leave',
                starts_at: '2027-01-20 00:00',
                ends_at: '2027-01-22 00:00',
                note: 'Trip',
            },
        });
    });

    describe('a box that can not be read', () => {
        const WRONG_LAST = [
            ['25/1/27', 'forms.date.format', {}],
            ['31/02/2027', 'forms.date.not_real', {}],
            ['19/01/2027', 'forms.date.before_min', { date: '20/01/2027' }],
        ] as const;

        const FIRST = like('en', 'schedule.exceptions.first_day');
        const LAST = like('en', 'schedule.exceptions.last_day');
        const START = like('en', 'schedule.field.start');
        const END = like('en', 'schedule.field.end');

        type Sheet = Awaited<ReturnType<typeof openSheet>>;
        const box = (sheet: Sheet, name: RegExp) =>
            sheet.getByRole('textbox', { name });
        const add = (sheet: Sheet) =>
            sheet.getByRole('button', {
                name: w('en', 'schedule.exceptions.add_confirm'),
            });

        it.each(WRONG_LAST)(
            'last day %s: says so and sends nothing, never a leave of one day',
            async (typed, key, values) => {
                const user = userEvent.setup();
                renderKit(doctorEditor());
                const sheet = await openSheet(user);
                await user.type(box(sheet, FIRST), '20/01/2027');
                await user.type(box(sheet, LAST), typed);

                expect(sheet.getByText(like('en', key, values))).toBeVisible();
                expect(box(sheet, LAST)).toHaveAttribute(
                    'aria-invalid',
                    'true',
                );
                await user.click(add(sheet));
                expect(sent).toEqual([]);

                await user.clear(box(sheet, LAST));
                await user.type(box(sheet, LAST), '25/01/2027');
                expect(box(sheet, LAST)).not.toHaveAttribute('aria-invalid');
                await user.click(add(sheet));
                expect(sent[0]!.action.data).toMatchObject({
                    starts_at: '2027-01-20 00:00',
                    ends_at: '2027-01-26 00:00',
                });
            },
        );

        it('last day left behind by a first day that moved: says so, and is good again when it moves back', async () => {
            const user = userEvent.setup();
            renderKit(doctorEditor());
            const sheet = await openSheet(user);
            await user.type(box(sheet, FIRST), '20/01/2027');
            await user.type(box(sheet, LAST), '22/01/2027');
            await user.clear(box(sheet, FIRST));
            await user.type(box(sheet, FIRST), '25/01/2027');
            await user.click(add(sheet));
            expect(
                sheet.getByText(
                    like('en', 'forms.date.before_min', { date: '25/01/2027' }),
                ),
            ).toBeVisible();
            expect(sent).toEqual([]);

            await user.clear(box(sheet, FIRST));
            await user.type(box(sheet, FIRST), '21/01/2027');
            expect(box(sheet, LAST)).toHaveValue('22/01/2027');
            await user.click(add(sheet));
            expect(sent[0]!.action.data).toMatchObject({
                starts_at: '2027-01-21 00:00',
                ends_at: '2027-01-23 00:00',
            });
        });

        it('last day emptied again: a leave of one day, as the hint says', async () => {
            const user = userEvent.setup();
            renderKit(doctorEditor());
            const sheet = await openSheet(user);
            await user.type(box(sheet, FIRST), '20/01/2027');
            await user.type(box(sheet, LAST), '25/1/27');
            await user.clear(box(sheet, LAST));
            await user.click(add(sheet));

            expect(sent[0]!.action.data).toMatchObject({
                ends_at: '2027-01-21 00:00',
            });
        });

        it.each([
            ['20/1/27', 'forms.date.format', {}],
            ['31/02/2027', 'forms.date.not_real', {}],
            ['14/01/2027', 'forms.date.before_min', { date: '15/01/2027' }],
        ] as const)(
            'first day %s: says what is wrong with it',
            async (typed, key, values) => {
                const user = userEvent.setup();
                renderKit(doctorEditor());
                const sheet = await openSheet(user);
                await user.type(box(sheet, FIRST), typed);
                await user.click(add(sheet));

                expect(sheet.getByText(like('en', key, values))).toBeVisible();
                expect(sent).toEqual([]);
            },
        );

        it.each([
            ['start', START, END],
            ['end', END, START],
        ] as const)(
            '%s: says what is wrong with the time',
            async (_name, wrong, right) => {
                const user = userEvent.setup();
                renderKit(doctorEditor());
                const sheet = await openSheet(user);
                await user.click(
                    sheet.getByRole('checkbox', {
                        name: w('en', 'schedule.exceptions.whole_days'),
                    }),
                );
                await user.type(box(sheet, FIRST), '20/01/2027');
                await user.type(box(sheet, right), '10:00');
                await user.type(box(sheet, wrong), '25:99');
                await user.click(add(sheet));

                expect(
                    sheet.getByText(w('en', 'forms.time.invalid')),
                ).toBeVisible();
                expect(box(sheet, wrong)).toHaveAttribute(
                    'aria-invalid',
                    'true',
                );
                expect(sent).toEqual([]);
            },
        );

        it('does not stand in the way once its box is gone, and comes back empty', async () => {
            const user = userEvent.setup();
            renderKit(doctorEditor());
            const sheet = await openSheet(user);
            const kind = sheet.getByRole('combobox', { name: /^Kind/ });
            await user.type(box(sheet, FIRST), '20/01/2027');
            await user.type(box(sheet, LAST), '25/1/27');
            await user.selectOptions(kind, 'break');
            await user.type(box(sheet, START), '10:00');
            await user.type(box(sheet, END), '11:00');
            await user.click(add(sheet));
            expect(sent[0]!.action.data).toMatchObject({
                kind: 'break',
                starts_at: '2027-01-20 10:00',
                ends_at: '2027-01-20 11:00',
            });

            sent[0]!.options.onFinish?.();
            await user.selectOptions(kind, 'leave');
            expect(box(sheet, LAST)).toHaveValue('');
            expect(box(sheet, LAST)).not.toHaveAttribute('aria-invalid');
        });

        it('keeps its words when another kind leaves the box where it is', async () => {
            const user = userEvent.setup();
            renderKit(
                <ScheduleEditor
                    plan={weeklyPlan()}
                    actions={SCHEDULE_ACTIONS}
                    isStaff
                    run={run}
                />,
            );
            const sheet = await openSheet(user);
            await user.type(box(sheet, FIRST), '20/01/2027');
            await user.type(box(sheet, LAST), '25/1/27');
            await user.selectOptions(
                sheet.getByRole('combobox', { name: /^Kind/ }),
                'leave',
            );
            await user.type(
                box(sheet, like('en', 'schedule.field.reason')),
                'Asked by phone',
            );
            await user.click(add(sheet));

            expect(box(sheet, LAST)).toHaveValue('25/1/27');
            expect(sheet.getByText(w('en', 'forms.date.format'))).toBeVisible();
            expect(sent).toEqual([]);
        });
    });

    it('starts a day off today with the next five minutes, not in the past', async () => {
        vi.useFakeTimers({
            now: new Date('2027-01-15T06:01:00Z'),
            toFake: ['Date'],
        });
        const user = userEvent.setup();
        renderKit(doctorEditor());
        const sheet = await openSheet(user);
        await user.type(
            sheet.getByRole('textbox', { name: /^First day/ }),
            '15/01/2027',
        );
        await user.click(sheet.getByRole('button', { name: 'Add this' }));
        vi.useRealTimers();

        expect(sent[0]!.action.data).toMatchObject({
            starts_at: '2027-01-15 12:05',
            ends_at: '2027-01-16 00:00',
        });
    });

    it('sends extra hours that end at midnight with their minutes and kinds', async () => {
        const user = userEvent.setup();
        renderKit(doctorEditor());
        const sheet = await openSheet(user);
        await user.selectOptions(
            sheet.getByRole('combobox', { name: /^Kind/ }),
            'extra_hours',
        );
        await user.type(
            sheet.getByRole('textbox', { name: /^Date/ }),
            '20/01/2027',
        );
        await user.type(
            sheet.getByRole('textbox', { name: /^Start/ }),
            '9:00 pm',
        );
        await user.type(
            sheet.getByRole('textbox', { name: /^End/ }),
            '12:00 am',
        );
        await user.click(sheet.getByRole('checkbox', { name: 'Audio' }));
        await user.click(sheet.getByRole('button', { name: 'Add this' }));

        expect(sent[0]!.action.data).toEqual({
            kind: 'extra_hours',
            starts_at: '2027-01-20 21:00',
            ends_at: '2027-01-21 00:00',
            note: null,
            slot_minutes: 15,
            modes: ['video'],
        });
    });

    it('sends nothing without a date, and shows the words of the server', async () => {
        const user = userEvent.setup();
        renderKit(doctorEditor());
        const sheet = await openSheet(user);
        expect(
            sheet.queryByRole('option', { name: 'Blocked time' }),
        ).not.toBeInTheDocument();
        await user.click(sheet.getByRole('button', { name: 'Add this' }));
        expect(sheet.getByText('Enter a date.')).toBeInTheDocument();
        expect(sent).toEqual([]);

        await user.type(
            sheet.getByRole('textbox', { name: /^First day/ }),
            '20/01/2027',
        );
        await user.click(sheet.getByRole('button', { name: 'Add this' }));
        sent[0]!.options.onError?.({
            starts_at: 'This time is already there.',
            form: 'Too many.',
        });
        sent[0]!.options.onFinish?.();
        expect(
            await sheet.findByText('This time is already there.'),
        ).toBeInTheDocument();
        expect(sheet.getByText('Too many.')).toBeInTheDocument();
    });

    it('asks before it removes one', async () => {
        const user = userEvent.setup();
        renderKit(doctorEditor(weeklyPlan({ exceptions: [planException()] })));
        await user.click(
            screen.getByRole('button', { name: /^Remove Days off/ }),
        );
        expect(sent).toEqual([]);
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Remove',
            }),
        );
        expect(sent[0]!.action).toEqual({
            method: 'delete',
            url: '/console/schedule/exceptions/e1',
            data: {},
        });
    });
});

describe('for staff', () => {
    const actions = {
        save: '/admin/doctors/d1/schedule',
        addException: '/admin/doctors/d1/schedule/exceptions',
    };

    it('saves only with a reason, and asks for no preview', async () => {
        const fetchMock = previewAnswers(500, {});
        const user = userEvent.setup();
        renderKit(
            <ScheduleEditor
                plan={weeklyPlan()}
                actions={actions}
                isStaff
                run={run}
            />,
        );
        await dropTuesday(user);
        await user.click(saveButton());
        const dialog = within(screen.getByRole('alertdialog'));
        expect(
            dialog.getByRole('button', { name: 'Save schedule' }),
        ).toBeDisabled();
        await user.type(
            dialog.getByRole('textbox', { name: /^Reason/ }),
            ' Asked by phone ',
        );
        await user.click(dialog.getByRole('button', { name: 'Save schedule' }));

        expect(fetchMock).not.toHaveBeenCalled();
        expect(sent[0]!.action).toMatchObject({
            url: '/admin/doctors/d1/schedule',
            data: { version: 4, reason: 'Asked by phone' },
        });

        // No answer that says yes or no: a server that failed, a line that died.
        act(() => sent[0]!.options.onFinish?.());
        expect(dialog.getByRole('textbox', { name: /^Reason/ })).toHaveValue(
            ' Asked by phone ',
        );
        expect(
            dialog.getByRole('button', { name: 'Save schedule' }),
        ).toBeEnabled();
        act(() => {
            sent[0]!.options.onSuccess?.({} as Page);
            sent[0]!.options.onFinish?.();
        });
        expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
    });

    it.each(['onSuccess', 'onError', 'onDeferred'] as const)(
        'removes one with a reason, which stays until the answer is there (%s)',
        async (answer) => {
            const user = userEvent.setup();
            renderKit(
                <ScheduleEditor
                    plan={weeklyPlan({ exceptions: [planException()] })}
                    actions={actions}
                    isStaff
                    run={run}
                />,
            );
            await user.click(
                screen.getByRole('button', { name: /^Remove Days off/ }),
            );
            const dialog = within(screen.getByRole('alertdialog'));
            await user.type(
                dialog.getByRole('textbox', { name: /^Reason/ }),
                'Back again',
            );
            await user.click(dialog.getByRole('button', { name: 'Remove' }));
            act(() => sent[0]!.options.onFinish?.());
            expect(
                dialog.getByRole('textbox', { name: /^Reason/ }),
            ).toHaveValue('Back again');

            act(() => {
                sent[0]!.options[answer]?.({} as never);
                sent[0]!.options.onFinish?.();
            });
            expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
        },
    );

    it('blocks a time with a reason', async () => {
        const user = userEvent.setup();
        renderKit(
            <ScheduleEditor
                plan={weeklyPlan()}
                actions={actions}
                isStaff
                run={run}
            />,
        );
        await user.click(screen.getByRole('button', { name: 'Add' }));
        const sheet = within(screen.getByRole('dialog'));
        await user.type(
            sheet.getByRole('textbox', { name: /^First day/ }),
            '20/01/2027',
        );
        await user.click(sheet.getByRole('button', { name: 'Add this' }));
        expect(sheet.getByText('Write the reason.')).toBeInTheDocument();
        await user.type(
            sheet.getByRole('textbox', { name: /^Reason/ }),
            'Complaint review',
        );
        await user.click(sheet.getByRole('button', { name: 'Add this' }));

        expect(sent).toHaveLength(1);
        expect(sent[0]!.action.data).toEqual({
            kind: 'blocked',
            starts_at: '2027-01-20 00:00',
            ends_at: '2027-01-21 00:00',
            note: null,
            reason: 'Complaint review',
        });
    });
});
