// The question before a document goes away: it closes when it is gone, not when the server failed (WALK-W23A-2, N1).
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { expect, it, vi } from 'vite-plus/test';
import { degreePdf } from '@/kit/test/doctor-own-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { OwnCredentials } from './own-credentials';

type Options = { onSuccess?: () => void; onFinish?: () => void };

it('asks until the document is gone', async () => {
    const remove = vi.fn();
    Object.assign(router, { delete: remove });
    const user = userEvent.setup();
    renderKit(
        <OwnCredentials
            credentials={[{ ...degreePdf, removeUrl: '/console/documents/1' }]}
        />,
    );
    const name = w('en', 'doctors.document.remove');
    await user.click(screen.getByRole('button', { name: new RegExp(name) }));
    const dialog = within(screen.getByRole('alertdialog'));
    await user.click(dialog.getByRole('button', { name }));
    const { onSuccess, onFinish } = remove.mock.lastCall?.[1] as Options;

    act(() => onFinish?.());
    expect(screen.getByRole('alertdialog')).toBeVisible();
    expect(dialog.getByRole('button', { name })).toBeEnabled();

    act(() => {
        onSuccess?.();
        onFinish?.();
    });
    expect(screen.queryByRole('alertdialog')).toBeNull();
});
