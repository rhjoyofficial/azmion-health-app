// A failure must not close a window with typed words in it: the person would think that the fee was set. These windows close in
// onSuccess, and onFinish, which comes after every answer, only ends the waiting.
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type { RunOptions } from '@/kit/auth/step-up-dialog';
import { renderKit } from '@/kit/test/render';
import type { FeeRow } from '@/types/doctors-pages';
import { AmountSheet } from './amount-sheet';
import { FeeTable } from './fee-table';

const run = vi.fn();
const onClose = vi.fn();
const options = () => run.mock.lastCall![1] as RunOptions;
/** Nothing but the end of the visit: what every failure has in common. */
const fails = () =>
    act(() => {
        options().onFinish?.();
    });
const works = () =>
    act(() => {
        options().onSuccess?.({} as never);
        options().onFinish?.();
    });

beforeEach(() => vi.clearAllMocks());

describe('after a failure', () => {
    it('the form of an amount stays open with what was typed', async () => {
        const user = userEvent.setup();
        renderKit(
            <AmountSheet
                title="Set a fee"
                description="In whole taka"
                submitLabel="Set"
                bounds={{ minTaka: 100, maxTaka: 5000 }}
                asksReason
                url="/fees"
                run={run}
                onClose={onClose}
            />,
        );
        const sheet = within(screen.getByRole('dialog'));
        const [amount, reason] = sheet.getAllByRole('textbox');
        await user.type(amount, '900');
        await user.type(reason, 'A new price list');
        await user.click(sheet.getByRole('button', { name: 'Set' }));
        expect(run).toHaveBeenCalledTimes(1);

        fails();
        expect(onClose).not.toHaveBeenCalled();
        expect(reason).toHaveValue('A new price list');
        expect(sheet.getByRole('button', { name: 'Set' })).toBeEnabled();

        works();
        expect(onClose).toHaveBeenCalledTimes(1);
    });

    it('the question before a price is taken back stays open', async () => {
        const user = userEvent.setup();
        const later: FeeRow = {
            id: 'f1',
            kind: 'scheduled',
            mode: 'video',
            feeTaka: 900,
            validFrom: '2027-02-01',
            isFuture: true,
            withdraw: { url: '/fees/f1', stepUp: false },
        } as FeeRow;
        renderKit(<FeeTable name="Dr. Karim" fees={[later]} run={run} />);
        await user.click(screen.getByRole('button', { name: /Dr\. Karim/ }));
        const question = within(screen.getByRole('alertdialog'));
        await user.type(question.getByRole('textbox'), 'A wrong day');
        await user.click(question.getAllByRole('button').at(-1)!);
        expect(run).toHaveBeenCalledTimes(1);

        fails();
        expect(screen.getByRole('alertdialog')).toBeInTheDocument();
        expect(question.getByRole('textbox')).toHaveValue('A wrong day');

        works();
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });
});
