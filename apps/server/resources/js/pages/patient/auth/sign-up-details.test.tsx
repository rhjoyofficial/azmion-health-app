// WB-15 sign-up details: name, birth date (DD/MM/YYYY as typed), sex, district then upazila,
// language and the PIN twice; the client checks before sending. Both languages.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SignUpDetailsPageProps } from '@/types/auth-pages';
import SignUpDetails from './sign-up-details';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: SignUpDetailsPageProps = {
    phoneMasked: '*******678',
    ownAccountAge: 18,
    districts: [
        { id: 'dist-1', name: 'Barguna' },
        { id: 'dist-2', name: 'Dhaka' },
    ],
    upazilas: [
        { id: 'upa-1', districtId: 'dist-1', name: 'Amtali' },
        { id: 'upa-2', districtId: 'dist-2', name: 'Savar' },
    ],
    sexes: ['female', 'male', 'other'],
    languages: ['bn', 'en'],
    pinLength: 6,
    takesInvites: true,
    problem: null,
    actions: { submit: '/app/sign-up/details', back: '/app/sign-up/back' },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('sign-up details, %s', (locale) => {
    it('has every field and no axe violation', async () => {
        const { container } = renderKit(<SignUpDetails {...props} />, {
            locale,
        });

        expect(screen.getAllByRole('combobox')).toHaveLength(2);
        await expectNoAxeViolations(container);
    });
});

describe('sign-up details', () => {
    it('says what is missing and sends nothing', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpDetails {...props} />);

        await user.click(
            screen.getByRole('button', { name: 'Create account' }),
        );

        expect(post).not.toHaveBeenCalled();
        const summary = screen.getByRole('alert');
        expect(summary).toHaveFocus();
        expect(summary).toHaveTextContent('Type your name.');
        expect(summary).toHaveTextContent('Type your date of birth.');
    });

    it('refuses a birth date under the own-account age before sending (the server checks again)', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpDetails {...props} />);

        await user.type(
            screen.getByRole('textbox', { name: /Date of birth/ }),
            '01/01/2020',
        );
        await user.click(
            screen.getByRole('button', { name: 'Create account' }),
        );

        expect(post).not.toHaveBeenCalled();
        expect(screen.getByRole('alert')).toHaveTextContent(
            'You must be at least 18 years old.',
        );
        expect(
            screen.getByRole('textbox', { name: /Date of birth/ }),
        ).toHaveAttribute('aria-invalid', 'true');
    });

    it('asks for an invite code only while invites are taken, and says what the friend will see', () => {
        const { unmount } = renderKit(<SignUpDetails {...props} />);
        expect(
            screen.getByRole('textbox', { name: /Invite code/ }),
        ).toHaveAccessibleDescription(
            'Only if somebody gave you one. This is not the code of a family invitation. If the code is not known, your account is made without it. Whoever invited you may see later that a reward came, never your name or why.',
        );
        unmount();

        renderKit(<SignUpDetails {...props} takesInvites={false} />);
        expect(
            screen.queryByRole('textbox', { name: /Invite code/ }),
        ).toBeNull();
    });

    it('lists the upazilas of the chosen district only', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpDetails {...props} />);

        const upazila = screen.getByRole('combobox', { name: /Upazila/ });
        expect(upazila).toBeDisabled();
        await user.selectOptions(
            screen.getByRole('combobox', { name: /District/ }),
            'dist-1',
        );

        expect(upazila).toBeEnabled();
        expect(
            screen.getByRole('option', { name: 'Amtali' }),
        ).toBeInTheDocument();
        expect(screen.queryByRole('option', { name: 'Savar' })).toBeNull();
    });

    it('sends the details with the birth date as DD/MM/YYYY', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpDetails {...props} />);

        await user.type(
            screen.getByRole('textbox', { name: /Full name/ }),
            'Morium Khatun',
        );
        await user.type(
            screen.getByRole('textbox', { name: /Date of birth/ }),
            '15/01/1990',
        );
        await user.click(screen.getByRole('radio', { name: 'Female' }));
        await user.selectOptions(
            screen.getByRole('combobox', { name: /District/ }),
            'dist-1',
        );
        await user.selectOptions(
            screen.getByRole('combobox', { name: /Upazila/ }),
            'upa-1',
        );
        await user.type(
            screen.getByLabelText(/Set a 6-digit PIN/, { selector: 'input' }),
            '582017',
        );
        await user.type(
            screen.getByLabelText(/Type the PIN again/, { selector: 'input' }),
            '582017',
        );
        await user.click(
            screen.getByRole('button', { name: 'Create account' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/app/sign-up/details',
            {
                name: 'Morium Khatun',
                birth_date: '15/01/1990',
                sex: 'female',
                district_id: 'dist-1',
                upazila_id: 'upa-1',
                language: 'bn',
                pin: '582017',
                pin_confirmation: '582017',
            },
            expect.any(Object),
        );
        // Many keystrokes: slow when the whole suite runs in parallel.
    }, 20_000);

    it('back posts to its own URL', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpDetails {...props} />);

        await user.click(screen.getByRole('button', { name: 'Back' }));

        expect(post.mock.calls[0]?.[0]).toBe('/app/sign-up/back');
    });
});
