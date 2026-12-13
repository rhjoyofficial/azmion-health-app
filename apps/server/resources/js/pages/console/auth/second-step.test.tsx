// Console second-step page (plan-WP-07 decisions 10, 21, R1, R6), both languages.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SecondStepPageProps } from '@/types/auth-pages';
import ConsoleSecondStep from './second-step';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: SecondStepPageProps = {
    surface: 'console',
    method: 'pin',
    recoveryAllowed: false,
    phoneMasked: '*******678',
    problem: null,
    state: 'ready',
    actions: {
        submit: '/console/sign-in/second-step',
        forgotPin: null,
        cancel: '/console/sign-in/cancel',
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('console second step, %s', (locale) => {
    it.each(['ready', 'locked'] as const)(
        '%s: no axe violation',
        async (state) => {
            const { container } = renderKit(
                <ConsoleSecondStep
                    {...props}
                    state={state}
                    problem={
                        state === 'locked'
                            ? { code: 'pin_locked', minutes: 15 }
                            : null
                    }
                />,
                { locale },
            );

            expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(
                1,
            );
            await expectNoAxeViolations(container);
        },
    );
});

describe('console second step', () => {
    it('posts the PIN to the URL from the props', async () => {
        const user = userEvent.setup();
        renderKit(<ConsoleSecondStep {...props} />);

        await user.type(
            screen.getByLabelText(/Enter your PIN/, { selector: 'input' }),
            '482913',
        );

        await user.click(screen.getByRole('button', { name: 'Continue' }));
        expect(post).toHaveBeenCalledWith(
            '/console/sign-in/second-step',
            { pin: '482913' },
            expect.any(Object),
        );
    });

    it('R1: no Forgot PIN; the help says to ask an admin', () => {
        renderKit(<ConsoleSecondStep {...props} />);

        expect(screen.queryByText('Forgot PIN?')).toBeNull();
        expect(
            screen.getByText(/Ask an admin to reset your second step/),
        ).toBeInTheDocument();
    });

    it('R6: with an authenticator the page has no PIN field', () => {
        renderKit(
            <ConsoleSecondStep {...props} method="totp" recoveryAllowed />,
        );

        expect(document.querySelector('input[type="password"]')).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Use a recovery code' }),
        ).toBeInTheDocument();
    });
});
