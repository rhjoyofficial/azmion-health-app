// The account step of the doctor sign-up (plan-WP-11 decision 6): name, sex, languages, BMDC number
// and the PIN twice; checked here first, and again by the server. Both languages.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SignUpAccountPageProps } from '@/types/doctors-pages';
import SignUpAccount from './account';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: SignUpAccountPageProps = {
    phoneMasked: '*******678',
    sexes: ['female', 'male', 'other'],
    languages: ['bn', 'en', 'hi', 'ur', 'ar'],
    pinLength: 6,
    problem: null,
    actions: {
        submit: '/console/sign-up/account',
        cancel: '/console/sign-up/cancel',
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('doctor sign-up account, %s', (locale) => {
    it('has every field and no axe violation', async () => {
        const { container } = renderKit(<SignUpAccount {...props} />, {
            locale,
        });

        expect(container.querySelectorAll('#sex [role="radio"]')).toHaveLength(
            3,
        );
        expect(screen.getAllByRole('checkbox')).toHaveLength(5);
        await expectNoAxeViolations(container);
    });
});

describe('doctor sign-up account', () => {
    it('says what is missing and sends nothing', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpAccount {...props} />);

        await user.click(
            screen.getByRole('button', { name: 'Create account' }),
        );

        expect(post).not.toHaveBeenCalled();
        const summary = screen.getByRole('alert');
        expect(summary).toHaveFocus();
        for (const words of [
            'Type your name.',
            'Choose one.',
            'Choose 1 to 5 languages from the list.',
            'Check the BMDC registration number. Write it as it stands on your certificate.',
        ]) {
            expect(summary).toHaveTextContent(words);
        }
    });

    it('sends the form once it is right', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpAccount {...props} />);

        await user.type(
            screen.getByRole('textbox', { name: /Full name/ }),
            ' Sample Nasrin Akter ',
        );
        await user.click(screen.getByRole('radio', { name: 'Female' }));
        await user.click(screen.getByRole('checkbox', { name: 'Bangla' }));
        await user.click(screen.getByRole('checkbox', { name: 'English' }));
        await user.type(
            screen.getByRole('textbox', { name: /BMDC registration number/ }),
            'SAMPLE-90210',
        );
        await user.type(
            screen.getByLabelText(/Set a 6-digit PIN/, { selector: 'input' }),
            '407193',
        );
        await user.type(
            screen.getByLabelText(/Type the PIN again/, { selector: 'input' }),
            '407193',
        );
        await user.click(
            screen.getByRole('button', { name: 'Create account' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/console/sign-up/account',
            {
                name: 'Sample Nasrin Akter',
                sex: 'female',
                languages: ['bn', 'en'],
                bmdc_number: 'SAMPLE-90210',
                pin: '407193',
                pin_confirmation: '407193',
            },
            expect.anything(),
        );
    });

    it('shows the masked number, and cancels', async () => {
        const user = userEvent.setup();
        renderKit(<SignUpAccount {...props} />);

        expect(screen.getByText('*******678')).toBeVisible();
        await user.click(screen.getByRole('button', { name: 'Cancel' }));

        expect(post).toHaveBeenCalledWith(
            '/console/sign-up/cancel',
            {},
            expect.anything(),
        );
    });

    it('shows a refusal of the server', () => {
        renderKit(
            <SignUpAccount
                {...props}
                problem={{
                    code: 'number_taken',
                    minutes: null,
                    triesLeft: null,
                }}
            />,
        );

        expect(screen.getByRole('alert')).toHaveTextContent(
            'This number already has an account.',
        );
    });
});
