// A reason of at least one character (WP-09 step 5, round 1 finding R1-11): every WP-09 write asks
// a reason with minLength 1, and the counting words read "Write at least 1 characters." and
// "1 more character needed.". With minLength 1 the dialog says what Figma AD-33 says instead:
// "Type a reason. Changes without a reason are not saved.", and the disabled Confirm is explained by
// "Type a reason first.". A longer minimum keeps the counting words (dialogs.test.tsx).
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { Button } from '@/kit/actions/button';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { ConfirmDialog } from './confirm-dialog';

function Harness({ onConfirm }: { onConfirm: (reason?: string) => void }) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <Button onClick={() => setOpen(true)}>Open</Button>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title="Change platform fee?"
                confirmLabel="Save change"
                onConfirm={onConfirm}
                reasonRequired={{ minLength: 1, maxLength: 500 }}
            />
        </>
    );
}

const words = {
    en: {
        hint: 'Type a reason. Changes without a reason are not saved.',
        blocked: 'Type a reason first.',
        open: 'Open',
        confirm: 'Save change',
        reason: /Reason/,
        counting: [/Write at least 1/, /more character/],
    },
    bn: {
        hint: 'কারণ লিখুন। কারণ ছাড়া কোনো পরিবর্তন সংরক্ষণ হয় না।',
        blocked: 'আগে কারণ লিখুন।',
        open: 'Open',
        confirm: 'Save change',
        reason: /কারণ/,
        counting: [/কমপক্ষে/, /আরও/],
    },
} as const;

describe.each(['en', 'bn'] as const)(
    'reason of one character, %s',
    (locale) => {
        it('says "type a reason" instead of counting characters, and still blocks an empty reason', async () => {
            const user = userEvent.setup();
            const onConfirm = vi.fn();
            const text = words[locale];
            renderKit(<Harness onConfirm={onConfirm} />, { locale });

            await user.click(screen.getByRole('button', { name: text.open }));
            const confirm = await screen.findByRole('button', {
                name: text.confirm,
            });
            const reason = screen.getByRole('textbox', { name: text.reason });

            // The field also names its counter ("0 of 500 characters"): the hint is part of it.
            expect(reason).toHaveAccessibleDescription(
                new RegExp(text.hint.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')),
            );
            expect(confirm).toBeDisabled();
            expect(confirm).toHaveAccessibleDescription(text.blocked);
            for (const counting of text.counting) {
                expect(screen.queryByText(counting)).toBeNull();
            }

            await user.type(reason, 'x');
            expect(confirm).toBeEnabled();
            await user.click(confirm);
            expect(onConfirm).toHaveBeenCalledWith('x');
            await expectNoAxeViolations(document.body);
        });
    },
);
