// Verifier round 2 (R2): the users name and email columns are nullable (migration
// 2026_12_12_000100; a patient may sign up with a phone only). The sidebar footer and the user
// menu still render for such a user, with placeholder initials and a placeholder name, and never
// show a phone number.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vite-plus/test';
import { NavUser } from '@/components/nav-user';
import { SidebarProvider } from '@/components/ui/sidebar';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import type { User } from '@/types';

const phoneOnly: User = {
    id: 'u-phone',
    name: null,
    email: null,
    email_verified_at: null,
    account_kind: 'patient',
};

function footerFor(user: User, locale: 'bn' | 'en' = 'en') {
    setPageProps({ auth: { user, permissions: [] }, sidebar: 'expanded' });

    return renderKit(
        <SidebarProvider defaultOpen>
            <NavUser />
        </SidebarProvider>,
        { locale },
    );
}

/** The footer button (the starter kit marks it with data-test, not data-testid). */
function sidebarButton(): HTMLElement {
    const button = document.querySelector<HTMLElement>(
        '[data-test="sidebar-menu-button"]',
    );

    expect(button).not.toBeNull();

    return button!;
}

/** The avatar circle: never empty, never digits (a phone number must not leak into it). */
function expectPlaceholderAvatar(scope: HTMLElement) {
    const avatar = scope.querySelector<HTMLElement>(
        '[data-slot="avatar-fallback"]',
    );

    expect(avatar).not.toBeNull();
    expect(
        (avatar!.textContent ?? '').trim() !== '' ||
            avatar!.querySelector('svg') !== null,
    ).toBe(true);
    expect(avatar!.textContent ?? '').not.toMatch(/[0-9০-৯]/u);
}

describe('a user with no name and no email', () => {
    it.each([
        { locale: 'en' as const, placeholder: 'Your account' },
        { locale: 'bn' as const, placeholder: 'আপনার অ্যাকাউন্ট' },
    ])(
        'renders the sidebar footer with a placeholder name ($locale)',
        ({ locale, placeholder }) => {
            footerFor(phoneOnly, locale);

            const button = sidebarButton();
            expect(within(button).getByText(placeholder)).toBeInTheDocument();
            expectPlaceholderAvatar(button);
            expect(button.textContent ?? '').not.toContain('null');
        },
    );

    it('renders the user menu with the placeholder and no empty email line', async () => {
        footerFor(phoneOnly);

        await userEvent.click(sidebarButton());

        const menu = await screen.findByRole('menu');
        expect(within(menu).getByText('Your account')).toBeInTheDocument();
        expectPlaceholderAvatar(menu);
        expect(menu.textContent ?? '').not.toContain('null');
        expect(menu.textContent ?? '').not.toMatch(/[0-9০-৯]/u);
    });
});

describe('a user with an email but no name', () => {
    it('shows the email as the name and takes the initial from it', () => {
        footerFor({ ...phoneOnly, email: 'rahima@example.com' });

        const button = sidebarButton();
        expect(
            within(button).getByText('rahima@example.com'),
        ).toBeInTheDocument();
        expect(
            button.querySelector('[data-slot="avatar-fallback"]')?.textContent,
        ).toBe('R');
    });
});

// Verifier round 3, LOW 5: an empty or blank name counts as no name.
describe('a user with a blank name', () => {
    it.each(['', '   '])('treats %j as missing and shows the email', (name) => {
        footerFor({ ...phoneOnly, name, email: 'rahima@example.com' });

        const button = sidebarButton();
        expect(
            within(button).getByText('rahima@example.com'),
        ).toBeInTheDocument();
        expect(
            button.querySelector('[data-slot="avatar-fallback"]')?.textContent,
        ).toBe('R');
    });

    it('shows the placeholder when the email is blank too', () => {
        footerFor({ ...phoneOnly, name: '', email: '' });

        const button = sidebarButton();
        expect(within(button).getByText('Your account')).toBeInTheDocument();
        expectPlaceholderAvatar(button);
    });
});
