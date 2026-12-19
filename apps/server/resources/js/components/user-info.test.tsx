// The shared `auth.user.name` is the person's name, or the masked phone (`*******678`) while no
// name exists (plan-WP-07 decision 34; plan-WP-06 R2 before it). The sidebar footer and the user
// menu render for every case: a masked phone never becomes avatar initials, a blank name shows the
// placeholder, and no full phone number is ever shown.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vite-plus/test';
import { NavUser } from '@/components/nav-user';
import { SidebarProvider } from '@/components/ui/sidebar';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import type { User } from '@/types';

const maskedPhoneUser: User = {
    id: 'u-phone',
    name: '*******678',
    account_kind: 'patient',
    roles: ['PAT'],
    active_role: null,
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

/** The avatar circle: the person icon, never a digit or a star (a phone must not leak into it). */
function expectPlaceholderAvatar(scope: HTMLElement) {
    const avatar = scope.querySelector<HTMLElement>(
        '[data-slot="avatar-fallback"]',
    );

    expect(avatar).not.toBeNull();
    expect(avatar!.querySelector('svg')).not.toBeNull();
    expect(avatar!.textContent ?? '').not.toMatch(/[0-9০-৯*]/u);
}

describe('a user known only by the masked phone', () => {
    it('shows the masked phone as the name and the person icon as the avatar', () => {
        footerFor(maskedPhoneUser);

        const button = sidebarButton();
        expect(within(button).getByText('*******678')).toBeInTheDocument();
        expectPlaceholderAvatar(button);
        expect(button.textContent ?? '').not.toMatch(/\d{4,}/u);
    });

    it('renders the user menu with the masked phone and a sign-out button', async () => {
        footerFor(maskedPhoneUser);

        await userEvent.click(sidebarButton());

        const menu = await screen.findByRole('menu');
        expect(within(menu).getByText('*******678')).toBeInTheDocument();
        expectPlaceholderAvatar(menu);
        expect(menu.textContent ?? '').not.toContain('null');
        expect(menu.textContent ?? '').not.toMatch(/\d{4,}/u);
    });
});

describe('a user with a name', () => {
    it('takes the initials from the name', () => {
        footerFor({ ...maskedPhoneUser, name: 'Rahima Begum' });

        const button = sidebarButton();
        expect(within(button).getByText('Rahima Begum')).toBeInTheDocument();
        expect(
            button.querySelector('[data-slot="avatar-fallback"]')?.textContent,
        ).toBe('RB');
    });
});

describe('a user with a blank name', () => {
    it.each([
        { name: '', locale: 'en' as const, placeholder: 'Your account' },
        { name: '   ', locale: 'bn' as const, placeholder: 'আপনার অ্যাকাউন্ট' },
    ])(
        'treats $name as missing and shows the placeholder ($locale)',
        ({ name, locale, placeholder }) => {
            footerFor({ ...maskedPhoneUser, name }, locale);

            const button = sidebarButton();
            expect(within(button).getByText(placeholder)).toBeInTheDocument();
            expectPlaceholderAvatar(button);
        },
    );
});
