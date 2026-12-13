// AD-01 admin sign-in, with the R24 account choice for a phone holding a staff and a partner
// account.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SignInPageProps } from '@/types/auth-pages';
import AdminSignIn from './sign-in';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: SignInPageProps = {
    surface: 'admin',
    step: 'phone',
    phoneMasked: null,
    codeLength: 6,
    resendAfterSeconds: 0,
    codeValidMinutes: 5,
    problem: null,
    devMessagesUrl: '/dev/messages',
    accounts: null,
    notice: null,
    actions: {
        sendCode: '/admin/sign-in/code',
        verifyCode: '/admin/sign-in/verify',
        changeNumber: '/admin/sign-in/change',
        chooseAccount: null,
        forgotPin: null,
    },
};

const choose: SignInPageProps = {
    ...props,
    step: 'choose_account',
    phoneMasked: '*******678',
    accounts: [
        { kind: 'staff', label: 'Operations (staff)' },
        { kind: 'partner', label: 'City Lab (partner)' },
    ],
    actions: { ...props.actions, chooseAccount: '/admin/sign-in/account' },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('admin sign-in, %s', (locale) => {
    it.each([
        ['phone', props],
        ['choose account', choose],
    ] as const)('%s: no axe violation', async (_name, page) => {
        const { container } = renderKit(<AdminSignIn {...page} />, { locale });

        expect(screen.getByRole('main')).toHaveAttribute('id', 'main');
        await expectNoAxeViolations(container);
    });
});

describe('admin sign-in', () => {
    it('R24: asks which account and posts the kind', async () => {
        const user = userEvent.setup();
        renderKit(<AdminSignIn {...choose} />);

        expect(
            screen.getByRole('heading', {
                level: 1,
                name: 'Choose an account',
            }),
        ).toBeInTheDocument();
        expect(screen.getByRole('radio', { name: /Operations/ })).toBeChecked();
        await user.click(screen.getByRole('button', { name: 'Continue' }));

        expect(post).toHaveBeenCalledWith(
            '/admin/sign-in/account',
            { kind: 'staff' },
            expect.any(Object),
        );
    });

    it('a code request shows the testing hint with the message log link', () => {
        renderKit(
            <AdminSignIn {...props} step="code" phoneMasked="*******678" />,
        );

        expect(
            screen.getByRole('link', { name: /Open the message log/ }),
        ).toHaveAttribute('href', '/dev/messages');
    });
});
