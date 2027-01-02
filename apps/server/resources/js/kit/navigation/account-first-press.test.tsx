// The menu of an account comes after the first look (later.ts). A file of its own: the menu is fetched once for a whole file, and here
// nobody has fetched it before the press.
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { UserMenu } from './account';

const name = 'Account menu for Rafiq Hasan';

it('opens with the very first press, also when the menu is still on its way', async () => {
    renderKit(<UserMenu name="Rafiq Hasan" signOutHref="/logout" />);
    const early = screen.getByRole('button', { name });
    expect(early).toHaveAttribute('aria-haspopup', 'menu');
    expect(early).toHaveAttribute('aria-expanded', 'false');

    act(() => early.click());
    expect(early).toBeVisible();
    expect(
        await screen.findByRole('menuitem', { name: 'Sign out' }),
    ).toBeInTheDocument();
    expect(early).not.toBeInTheDocument();

    // Closed with the keyboard, the focus is back on the button.
    await userEvent.setup().keyboard('{Escape}');
    expect(screen.queryByRole('menu')).toBeNull();
    expect(screen.getByRole('button', { name })).toHaveFocus();
});
