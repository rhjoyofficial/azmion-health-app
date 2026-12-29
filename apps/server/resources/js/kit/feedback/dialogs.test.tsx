// Group B dialogs (plan-WP-06 decision 26, rows 29 to 31): focus trap, focus start on the safe
// button, Escape closes, focus returns to the opener, reason-required Confirm stays disabled.
import { fireEvent, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { Button } from '@/kit/actions/button';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { ConfirmDialog } from './confirm-dialog';
import type { ConfirmDialogProps } from './confirm-dialog';
import { Dialog } from './dialog';
import { Sheet } from './sheet';

function ConfirmHarness(
    props: Partial<ConfirmDialogProps> & {
        onConfirm?: ConfirmDialogProps['onConfirm'];
    },
) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <Button onClick={() => setOpen(true)}>Open</Button>
            <Button>Elsewhere</Button>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title="Cancel this consult?"
                description="300৳ goes back to your bKash. This cannot be undone."
                confirmLabel="Cancel consult"
                cancelLabel="Keep it"
                onConfirm={props.onConfirm ?? vi.fn()}
                {...props}
            />
        </>
    );
}

describe('ConfirmDialog', () => {
    it('opens as an alertdialog with its title and description, focus on the safe button', async () => {
        const user = userEvent.setup();
        renderKit(<ConfirmHarness tone="danger" />);

        await user.click(screen.getByRole('button', { name: 'Open' }));

        const dialog = await screen.findByRole('alertdialog', {
            name: 'Cancel this consult?',
        });
        expect(dialog).toHaveAccessibleDescription(/This cannot be undone/);
        expect(screen.getByRole('button', { name: 'Keep it' })).toHaveFocus();
        await expectNoAxeViolations(document.body);
    });

    it('traps focus inside while open', async () => {
        const user = userEvent.setup();
        renderKit(<ConfirmHarness />);

        await user.click(screen.getByRole('button', { name: 'Open' }));
        await screen.findByRole('alertdialog');

        for (let step = 0; step < 4; step++) {
            await user.tab();
            expect(screen.getByRole('alertdialog')).toContainElement(
                document.activeElement as HTMLElement,
            );
        }
    });

    // The answer to the action can come while the window is still going away (WALK-W12A-4, 3).
    it('leaves the focus where the page has put it meanwhile', async () => {
        const user = userEvent.setup();
        renderKit(<ConfirmHarness />);
        const opener = screen.getByRole('button', { name: 'Open' });
        const news = screen.getByRole('button', { name: 'Elsewhere' });
        const returned = vi.fn();

        await user.click(opener);
        await screen.findByRole('alertdialog');
        opener.addEventListener('focus', returned);
        fireEvent.click(screen.getByRole('button', { name: 'Keep it' }));
        news.focus();
        // Radix gives the focus back in the next turn.
        await new Promise((done) => setTimeout(done, 20));

        expect(news).toHaveFocus();
        expect(returned).not.toHaveBeenCalled();
    });

    it('Escape cancels and focus returns to the opener', async () => {
        const user = userEvent.setup();
        const onConfirm = vi.fn();
        renderKit(<ConfirmHarness onConfirm={onConfirm} />);
        const opener = screen.getByRole('button', { name: 'Open' });

        await user.click(opener);
        await screen.findByRole('alertdialog');
        await user.keyboard('{Escape}');

        await waitFor(() =>
            expect(screen.queryByRole('alertdialog')).toBeNull(),
        );
        expect(opener).toHaveFocus();
        expect(onConfirm).not.toHaveBeenCalled();
    });

    it('Confirm calls onConfirm once', async () => {
        const user = userEvent.setup();
        const onConfirm = vi.fn();
        renderKit(<ConfirmHarness onConfirm={onConfirm} />);

        await user.click(screen.getByRole('button', { name: 'Open' }));
        await user.click(
            await screen.findByRole('button', { name: 'Cancel consult' }),
        );

        expect(onConfirm).toHaveBeenCalledOnce();
        expect(onConfirm).toHaveBeenCalledWith(undefined);
    });

    it('the default cancel words follow the page language', async () => {
        const user = userEvent.setup();
        renderKit(<ConfirmHarness cancelLabel={undefined} />, {
            locale: 'bn',
        });

        await user.click(screen.getByRole('button', { name: 'Open' }));

        expect(
            await screen.findByRole('button', { name: 'বাতিল' }),
        ).toHaveFocus();
    });

    it('reason required: Confirm stays disabled until the minimum length, then sends the trimmed reason', async () => {
        const user = userEvent.setup();
        const onConfirm = vi.fn();
        renderKit(
            <ConfirmHarness
                onConfirm={onConfirm}
                reasonRequired={{ minLength: 10 }}
            />,
        );

        await user.click(screen.getByRole('button', { name: 'Open' }));
        const confirm = await screen.findByRole('button', {
            name: 'Cancel consult',
        });
        const reason = screen.getByRole('textbox', { name: /Reason/ });

        expect(confirm).toBeDisabled();
        expect(reason).toHaveAccessibleDescription(
            /Write at least 10 characters/,
        );

        await user.type(reason, '  too short ');
        expect(confirm).toBeDisabled();
        expect(confirm).toHaveAccessibleDescription(/1 more character needed/);

        await user.type(reason, 'xx');
        expect(confirm).toBeEnabled();

        await user.click(confirm);
        expect(onConfirm).toHaveBeenCalledWith('too short xx');
        await expectNoAxeViolations(document.body);
    });

    it('reason required: spaces alone never count', async () => {
        const user = userEvent.setup();
        renderKit(<ConfirmHarness reasonRequired={{ minLength: 3 }} />);

        await user.click(screen.getByRole('button', { name: 'Open' }));
        await user.type(
            await screen.findByRole('textbox', { name: /Reason/ }),
            '          ',
        );

        expect(
            screen.getByRole('button', { name: 'Cancel consult' }),
        ).toBeDisabled();
    });

    it('busy: Confirm shows loading, Cancel and Escape do nothing', async () => {
        const user = userEvent.setup();
        const onOpenChange = vi.fn();
        renderKit(
            <ConfirmDialog
                open
                onOpenChange={onOpenChange}
                title="Pay 300৳?"
                confirmLabel="Pay"
                onConfirm={vi.fn()}
                busy
            />,
        );

        const dialog = await screen.findByRole('alertdialog');
        expect(screen.getByRole('button', { name: /Pay/ })).toHaveAttribute(
            'aria-busy',
            'true',
        );
        expect(screen.getByRole('button', { name: 'Cancel' })).toBeDisabled();

        await user.keyboard('{Escape}');
        expect(dialog).toBeInTheDocument();
        expect(onOpenChange).not.toHaveBeenCalled();
    });
});

describe('Dialog (Info)', () => {
    function InfoHarness({ long = false }: { long?: boolean }) {
        const [open, setOpen] = useState(false);

        return (
            <>
                <Button onClick={() => setOpen(true)}>Why?</Button>
                <Dialog
                    open={open}
                    onOpenChange={setOpen}
                    title="Why we ask for your age"
                    description="Doctors need your age to choose the right medicine and dose."
                >
                    {long ? <p>{'Long text. '.repeat(200)}</p> : null}
                </Dialog>
            </>
        );
    }

    it('opens a dialog with one Got it button that has focus, and closes on it', async () => {
        const user = userEvent.setup();
        renderKit(<InfoHarness />);
        const opener = screen.getByRole('button', { name: 'Why?' });

        await user.click(opener);
        const dialog = await screen.findByRole('dialog', {
            name: 'Why we ask for your age',
        });
        expect(dialog).toHaveAccessibleDescription(/right medicine/);
        const gotIt = screen.getByRole('button', { name: 'Got it' });
        expect(gotIt).toHaveFocus();
        await expectNoAxeViolations(document.body);

        await user.click(gotIt);
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(opener).toHaveFocus();
    });

    it('Escape closes it and focus returns', async () => {
        const user = userEvent.setup();
        renderKit(<InfoHarness long />);
        const opener = screen.getByRole('button', { name: 'Why?' });

        await user.click(opener);
        await screen.findByRole('dialog');
        await user.keyboard('{Escape}');

        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(opener).toHaveFocus();
    });

    it('long content sits in a scroll area with its own label', async () => {
        renderKit(
            <Dialog open onOpenChange={vi.fn()} title="Terms">
                <p>{'Long text. '.repeat(200)}</p>
            </Dialog>,
            { locale: 'bn' },
        );

        await screen.findByRole('dialog');
        const body = document.querySelector('[data-slot="overlay-body"]');
        expect(body?.className).toMatch(/overflow-y-auto/);
        expect(screen.getByRole('button', { name: 'বুঝেছি' })).toBeVisible();
    });
});

describe('Sheet', () => {
    function SheetHarness() {
        const [open, setOpen] = useState(false);

        return (
            <>
                <Button onClick={() => setOpen(true)}>Add</Button>
                <Sheet
                    open={open}
                    onOpenChange={setOpen}
                    title="Add to your health vault"
                >
                    <Button>Take a photo</Button>
                </Sheet>
            </>
        );
    }

    it('opens a dialog with a title, traps focus, Cancel closes and focus returns', async () => {
        const user = userEvent.setup();
        renderKit(<SheetHarness />);
        const opener = screen.getByRole('button', { name: 'Add' });

        await user.click(opener);
        const sheet = await screen.findByRole('dialog', {
            name: 'Add to your health vault',
        });
        expect(sheet).toContainElement(document.activeElement as HTMLElement);
        await expectNoAxeViolations(document.body);

        for (let step = 0; step < 4; step++) {
            await user.tab();
            expect(sheet).toContainElement(
                document.activeElement as HTMLElement,
            );
        }

        await user.click(screen.getByRole('button', { name: 'Cancel' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(opener).toHaveFocus();
    });

    it('Escape closes it; the close button is named in the page language', async () => {
        const user = userEvent.setup();
        renderKit(<SheetHarness />, { locale: 'bn' });

        await user.click(screen.getByRole('button', { name: 'Add' }));
        await screen.findByRole('dialog');
        expect(screen.getByRole('button', { name: 'বন্ধ করুন' })).toBeVisible();

        await user.keyboard('{Escape}');
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('is a side sheet on wide screens and a bottom sheet under 768 px (classes)', async () => {
        renderKit(
            <Sheet open onOpenChange={vi.fn()} title="Filters">
                <p>Body</p>
            </Sheet>,
        );

        const sheet = await screen.findByRole('dialog');
        expect(sheet.className).toMatch(/max-md:bottom-0/);
        expect(sheet.className).toMatch(/md:right-0/);
    });
});
