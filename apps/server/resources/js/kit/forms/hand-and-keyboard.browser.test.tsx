// What a hand on a phone and a keyboard meet in every form of the kit: the whole row of a choice answers, a button that is busy keeps
// the focus, and a red question offers the way back first. Only a real browser has rows with a size and takes a focus away.
import { useState } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { Button } from '@/kit/actions/button';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { renderKitPage } from '@/kit/test/browser-pages';
import { Checkbox } from './checkbox';
import { RadioGroup } from './radio-group';

const settled = () => new Promise((done) => setTimeout(done, 100));

/** A press where a finger lands, whatever lies there. */
const pressAt = (x: number, y: number) =>
    (document.elementFromPoint(x, y) as HTMLElement | null)?.click();

describe('a row of 44 px', () => {
    const rowOf = (role: 'checkbox' | 'radio', name: string) => {
        const box = page.getByRole(role, { name }).element();
        const row = box.parentElement!.getBoundingClientRect();

        expect(row.height).toBeGreaterThanOrEqual(44);

        return { box, row, dot: box.getBoundingClientRect() };
    };

    it.each(['checkbox', 'radio'] as const)(
        'of a %s answers at its edges, in the gap and behind the words',
        async (role) => {
            await page.viewport(360, 640);
            const pressed = vi.fn();
            await renderKitPage(
                role === 'checkbox' ? (
                    <Checkbox
                        label="Fever"
                        checked={false}
                        onCheckedChange={pressed}
                    />
                ) : (
                    <RadioGroup
                        label="What is it?"
                        value={null}
                        options={[
                            { value: 'fever', label: 'Fever' },
                            { value: 'cough', label: 'Cough' },
                        ]}
                        onChange={pressed}
                    />
                ),
            );
            const { row, dot } = rowOf(role, 'Fever');
            const middle = dot.left + dot.width / 2;
            const words = row.left + 50;

            for (const [where, x, y] of [
                ['above the box', middle, row.top + 2],
                ['under the box', middle, row.bottom - 2],
                ['between box and words', dot.right + 6, row.top + 22],
                ['above the words', words, row.top + 2],
                ['under the words', words, row.bottom - 2],
                ['behind the words', row.right - 4, row.top + 22],
            ] as const) {
                pressed.mockClear();
                pressAt(x, y);
                expect(pressed, where).toHaveBeenCalledTimes(1);
            }
        },
    );

    it('of the line under it answers for itself', async () => {
        await page.viewport(360, 640);
        const chosen = vi.fn();
        await renderKitPage(
            <RadioGroup
                label="What is it?"
                value={null}
                options={[
                    { value: 'fever', label: 'Fever' },
                    { value: 'cough', label: 'Cough' },
                ]}
                onChange={chosen}
            />,
        );
        const { row, dot } = rowOf('radio', 'Cough');

        pressAt(dot.left + 10, row.top + 2);
        expect(chosen).toHaveBeenLastCalledWith('cough');
    });

    it('that is switched off stays off', async () => {
        const pressed = vi.fn();
        await renderKitPage(
            <Checkbox label="Fever" disabled onCheckedChange={pressed} />,
        );
        const { row, dot } = rowOf('checkbox', 'Fever');

        pressAt(dot.left + 10, row.top + 2);
        pressAt(row.right - 4, row.top + 22);
        expect(pressed).not.toHaveBeenCalled();
    });
});

describe('a button that is busy', () => {
    function Form({ sent }: { sent: () => void }) {
        const [isBusy, setBusy] = useState(false);

        return (
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    sent();
                    setBusy(true);
                }}
            >
                <input aria-label="Name" />
                {/* Many forms switch every button off while one of them works. */}
                <Button type="submit" loading={isBusy} disabled={isBusy}>
                    Save
                </Button>
                <button type="button" onClick={() => setBusy(false)}>
                    Answer
                </button>
            </form>
        );
    }

    it('keeps the focus, and is pressed once', async () => {
        const sent = vi.fn();
        await renderKitPage(<Form sent={sent} />);
        const save = page.getByRole('button', { name: 'Save' });
        (save.element() as HTMLElement).focus();

        await userEvent.keyboard('{Enter}');
        await settled();
        expect(sent).toHaveBeenCalledTimes(1);
        expect(document.activeElement).toBe(save.element());
        expect(save.element()).toHaveAttribute('aria-busy', 'true');
        expect(save.element()).toHaveAttribute('aria-disabled', 'true');

        await userEvent.keyboard('{Enter}');
        await userEvent.keyboard(' ');
        (save.element() as HTMLElement).click();
        // Enter in a field presses the button of the form.
        (page.getByRole('textbox').element() as HTMLElement).focus();
        await userEvent.keyboard('{Enter}');
        await settled();
        expect(sent).toHaveBeenCalledTimes(1);

        await userEvent.click(page.getByRole('button', { name: 'Answer' }));
        expect(save.element()).not.toHaveAttribute('aria-disabled');
        await userEvent.click(save);
        expect(sent).toHaveBeenCalledTimes(2);
    });
});

describe('a question on a phone', () => {
    it.each([
        ['danger', true],
        ['confirm', false],
    ] as const)('of the tone %s: cancel first %s', async (tone, isFirst) => {
        await page.viewport(360, 640);
        await renderKitPage(
            <ConfirmDialog
                open
                onOpenChange={() => {}}
                tone={tone}
                title="Go on?"
                confirmLabel="Yes"
                cancelLabel="No"
                onConfirm={() => {}}
            />,
        );
        const top = (name: string) =>
            page.getByRole('button', { name }).element().getBoundingClientRect()
                .top;

        expect(top('No') < top('Yes')).toBe(isFirst);
    });
});
