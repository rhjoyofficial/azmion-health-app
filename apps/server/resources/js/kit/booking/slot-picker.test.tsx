// The days and the times of a doctor: what can be pressed, what is said in words, and that the picker
// decides nothing itself.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { FreeDay, FreeTime } from '@/types/booking-pages';
import { SlotPicker } from './slot-picker';

const days: FreeDay[] = [
    { day: '2027-01-15', free: 0 },
    { day: '2027-01-16', free: 2 },
    { day: '2027-01-17', free: 1 },
];
const times: FreeTime[] = [
    {
        id: 't1',
        startsAt: '2027-01-16T10:00:00Z',
        endsAt: '2027-01-16T10:15:00Z',
        modes: ['video', 'audio'],
    },
    {
        id: 't2',
        startsAt: '2027-01-16T10:30:00Z',
        endsAt: '2027-01-16T10:45:00Z',
        modes: ['audio'],
    },
];
const onDay = vi.fn();
const onPick = vi.fn();
const picker = (
    over: Partial<Parameters<typeof SlotPicker<FreeTime>>[0]> = {},
) => (
    <SlotPicker
        day="2027-01-16"
        days={days}
        times={times}
        value={null}
        onDay={onDay}
        onPick={onPick}
        {...over}
    />
);
const t = (key: string, values = {}) =>
    w('en', `booking_find.times.${key}`, values);
const daysGroup = () => screen.getByRole('group', { name: t('day') });
const timesGroup = () => screen.getByRole('group', { name: t('time') });

useLooks();

beforeEach(() => {
    onDay.mockReset();
    onPick.mockReset();
    signedIn();
});

describe('SlotPicker', () => {
    it('names each day with what is free, in the words that are seen, and a full day cannot be pressed', () => {
        renderKit(picker());

        expect(
            within(daysGroup())
                .getAllByRole('button')
                .map((one) => one.textContent),
        ).toEqual([
            'Fri 15/01 None free',
            'Sat 16/01 2 free',
            'Sun 17/01 1 free',
        ]);
        expect(
            within(daysGroup()).getByRole('button', { name: /Fri 15/ }),
        ).toBeDisabled();
        expect(
            within(daysGroup()).getByRole('button', { pressed: true }),
        ).toHaveAccessibleName(/Sat 16/);
    });

    it('asks for another day and says which time was pressed', async () => {
        renderKit(picker());
        await userEvent.click(screen.getByRole('button', { name: /Sun 17/ }));
        await userEvent.click(screen.getByRole('button', { name: '4:30 pm' }));

        expect(onDay).toHaveBeenCalledExactlyOnceWith('2027-01-17');
        expect(onPick).toHaveBeenCalledExactlyOnceWith('t2');
    });

    it('marks the chosen time for a screen reader too and puts a price under it when asked', () => {
        renderKit(picker({ value: 't1', priceOf: () => '500৳' }));

        expect(
            within(timesGroup()).getByRole('button', { pressed: true }),
        ).toHaveAccessibleName('4:00 pm, 500৳');
    });

    it('ties the refusal to the times and lets nothing be pressed while it is busy', () => {
        renderKit(picker({ error: 'This time is gone.', disabled: true }));

        expect(timesGroup()).toHaveAccessibleDescription(/This time is gone/);
        expect(screen.getByRole('alert')).toHaveTextContent(
            'This time is gone.',
        );
        for (const button of screen.getAllByRole('button')) {
            expect(button).toBeDisabled();
        }
    });

    it('tells a full day from a doctor without any free time', () => {
        const { rerender } = renderKit(picker({ times: [] }));
        expect(screen.getByRole('status')).toHaveTextContent(t('none_title'));

        rerender(picker({ times: [], days: [{ day: '2027-01-15', free: 0 }] }));
        expect(screen.getByRole('status')).toHaveTextContent(
            t('none_any_title'),
        );
    });

    it.each(looks)(
        'has no accessibility fault in %s %s',
        async (locale, theme) => {
            wear(theme);
            const { container } = renderKit(picker({ value: 't1' }), {
                locale,
            });

            await expectNoAxeViolations(container);
        },
    );
});
