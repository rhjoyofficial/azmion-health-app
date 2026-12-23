// A form may say its own hint under the reason (WP-08: "write no name here", because a reason is kept
// as it was typed, also after the person's data is erased). Without one the dialog keeps its own.
import { screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { ConfirmDialog } from './confirm-dialog';

const HINT = 'Say why. Write no name here.';

function show(hint?: string) {
    renderKit(
        <ConfirmDialog
            open
            onOpenChange={vi.fn()}
            title="Lock this account?"
            confirmLabel="Lock"
            onConfirm={vi.fn()}
            reasonRequired={{ minLength: 1, maxLength: 300, hint }}
        />,
    );

    return screen.getByRole('textbox', { name: /^Reason/ });
}

describe('the hint of the reason', () => {
    it('is the one of the form when it has one', () => {
        expect(show(HINT)).toHaveAccessibleDescription(
            expect.stringContaining(HINT),
        );
    });

    it('is the one of the dialog when the form has none', () => {
        expect(show()).toHaveAccessibleDescription(
            expect.stringContaining(
                'Type a reason. Changes without a reason are not saved.',
            ),
        );
    });
});
