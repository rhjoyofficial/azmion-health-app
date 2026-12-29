// A page that was open too long (419) comes back with the error `expired`, which has no words: the toast of
// the server says it. Nothing was done, so every window stays open with what was typed in it, on every
// page that shuts its window after a refusal (review of wp/18a-failed, M7).
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { shiftsPage } from '@/kit/doctors/roster-samples';
import { ask, asked, colleagues, mine } from '@/kit/doctors/swap-samples';
import { WithdrawApplication } from '@/kit/doctors/withdraw-application';
import { signedIn, stepUp } from '@/kit/test/accounts';
import { pageAnswer, useFakeNetwork } from '@/kit/test/dead-line';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { vaultPageStates } from '@/kit/test/vault-pages';
import ConsoleShifts from './console/shifts/index';
import VaultItem from './patient/vault/item';

// The setup file replaces the router by mocks; this file needs the real one.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const original = await importOriginal<typeof import('@inertiajs/react')>();
    const { currentTestPage } = await import('@/kit/test/setup');

    return { ...original, Head: () => null, usePage: () => currentTestPage() };
});

const network = useFakeNetwork();
const press = async (name: string | RegExp, at = 0) =>
    userEvent.click((await screen.findAllByRole('button', { name })).at(at)!);
const inWindow = async (name: string) => {
    const [open] = [
        ...screen.queryAllByRole('alertdialog'),
        ...screen.queryAllByRole('dialog'),
    ];
    await userEvent.click(within(open).getByRole('button', { name }));
};
const vaultItem = vaultPageStates['patient/vault/item'].full.props;
const supervisor = <ConsoleShifts {...shiftsPage} />;

type Case = [
    name: string,
    page: ReactElement,
    /** Opens the window, types, sends; gives back what must still be there. */
    send: () => Promise<() => HTMLElement>,
];

const cases: Case[] = [
    [
        'change a paper',
        <VaultItem key="1" {...vaultItem} />,
        async () => {
            await press('Change name, kind or date');
            const name = await screen.findByLabelText(/Name of the paper/);
            await userEvent.clear(name);
            await userEvent.type(name, 'My long typed name');
            await inWindow('Save');

            return () => screen.getByDisplayValue('My long typed name');
        },
    ],
    [
        'delete a paper (a window of the shared run)',
        <VaultItem key="2" {...vaultItem} />,
        async () => {
            await press(w('en', 'vault_pages.action.delete'));
            await inWindow(w('en', 'vault_pages.delete.confirm'));

            return () => screen.getByRole('alertdialog');
        },
    ],
    [
        'add a doctor to a shift',
        supervisor,
        async () => {
            await press(w('en', 'roster.action.add'));
            const choice =
                await screen.findByRole<HTMLSelectElement>('combobox');
            await userEvent.selectOptions(choice, choice.options[1].value);
            const { value } = choice;
            await inWindow(w('en', 'roster.action.add'));

            return () => {
                const box = screen.getByRole('combobox');
                expect(box).toHaveValue(value);

                return box;
            };
        },
    ],
    [
        'answer a colleague',
        <ConsoleShifts
            key="4"
            {...shiftsPage}
            supervised={[]}
            swapAsks={[ask]}
        />,
        async () => {
            await press(w('en', 'roster_swaps.ask.accept'));
            await inWindow(w('en', 'roster_swaps.ask.accept'));

            return () => screen.getByRole('alertdialog');
        },
    ],
    [
        'take a request back',
        <ConsoleShifts
            key="5"
            {...shiftsPage}
            supervised={[]}
            colleagues={colleagues}
            shifts={[{ ...mine, swapRequest: asked }]}
        />,
        async () => {
            await press(w('en', 'roster_swaps.my.withdraw'));
            await inWindow(w('en', 'roster_swaps.my.withdraw'));

            return () => screen.getByRole('alertdialog');
        },
    ],
    [
        'withdraw an application',
        <WithdrawApplication key="6" url="/console/application/withdraw" />,
        async () => {
            await press(w('en', 'doctors.withdraw.button'));
            const dialog = screen.getByRole('alertdialog');
            await userEvent.type(dialog.querySelector('input')!, '482913');
            await inWindow(w('en', 'doctors.withdraw.confirm'));

            return () => {
                expect(dialog).not.toHaveTextContent(
                    w('en', 'auth.problem.generic'),
                );
                expect(dialog.querySelector('input')).toHaveValue('482913');

                return dialog;
            };
        },
    ],
];

describe('a page that was open too long keeps the window and what was typed', () => {
    it.each(cases)('%s', async (_name, page, send) => {
        signedIn({ stepUp }, '/start');
        network.reply = pageAnswer({ errors: { expired: '' } });
        renderKit(page);
        const kept = await send();
        await waitFor(() => expect(network.sent).toHaveLength(1));
        await act(() => new Promise((done) => setTimeout(done, 30)));

        expect(kept()).toBeVisible();
    });
});
