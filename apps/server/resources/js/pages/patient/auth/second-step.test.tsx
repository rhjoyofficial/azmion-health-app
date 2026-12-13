// Patient second-step page (plan-WP-07 decisions 10, 21, R1, R6), both languages.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SecondStepPageProps } from '@/types/auth-pages';
import PatientSecondStep from './second-step';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: SecondStepPageProps = {
    surface: 'patient_web',
    method: 'pin',
    recoveryAllowed: false,
    phoneMasked: '*******678',
    problem: null,
    state: 'ready',
    actions: {
        submit: '/patient/sign-in/second-step',
        forgotPin: '/app/pin/forgot',
        cancel: '/patient/sign-in/cancel',
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('patient second step, %s', (locale) => {
    it.each(['ready', 'locked'] as const)(
        '%s: no axe violation',
        async (state) => {
            const { container } = renderKit(
                <PatientSecondStep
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

describe('patient second step', () => {
    it('posts the PIN to the URL from the props', async () => {
        const user = userEvent.setup();
        renderKit(<PatientSecondStep {...props} />);

        await user.type(
            screen.getByLabelText(/Enter your PIN/, { selector: 'input' }),
            '482913',
        );

        await user.click(screen.getByRole('button', { name: 'Continue' }));
        expect(post).toHaveBeenCalledWith(
            '/patient/sign-in/second-step',
            { pin: '482913' },
            expect.any(Object),
        );
    });

    it('WB-16: always the PIN on a new browser, with Forgot PIN', () => {
        renderKit(<PatientSecondStep {...props} />);

        expect(
            screen.getByText(/This browser is new to your account/),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Forgot PIN?' }),
        ).toHaveAttribute('href', '/app/pin/forgot');
    });
});
