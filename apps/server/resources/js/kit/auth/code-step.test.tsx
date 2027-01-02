// The shared sign-in screens (plan-WP-07 decisions 7, 10, 24, R1, R3, R6, R24): phone, code,
// account choice, the second step and the set-PIN gate, in both languages, Light and Night, with
// no axe violation. Every POST goes to the URL from the props and carries no URL-built secret.
import { router } from '@inertiajs/react';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type {
    SecondStepPageProps,
    SetPinPageProps,
    SignInPageProps,
} from '@/types/auth-pages';
import {
    SecondStepScreen,
    SetPinScreen,
    SignInScreen,
    problemText,
} from './code-step';

// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

function signIn(extra: Partial<SignInPageProps> = {}): SignInPageProps {
    return {
        surface: 'patient_web',
        step: 'phone',
        phoneMasked: null,
        codeLength: 6,
        resendAfterSeconds: 0,
        codeValidMinutes: 5,
        problem: null,
        devMessagesUrl: null,
        accounts: null,
        notice: null,
        actions: {
            sendCode: '/app/sign-in/code',
            verifyCode: '/app/sign-in/verify',
            changeNumber: '/app/sign-in/change',
            chooseAccount: null,
            forgotPin: '/app/pin/forgot',
        },
        ...extra,
    };
}

function secondStep(
    extra: Partial<SecondStepPageProps> = {},
): SecondStepPageProps {
    return {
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
        ...extra,
    };
}

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

afterEach(() => {
    document.documentElement.classList.remove('dark');
    vi.useRealTimers();
});

describe.each([
    ['en', 'light'],
    ['bn', 'light'],
    ['en', 'night'],
    ['bn', 'night'],
] as const)('sign-in screens, %s, %s', (locale, theme) => {
    beforeEach(() => {
        if (theme === 'night') {
            document.documentElement.classList.add('dark');
        }
    });

    it.each([
        ['patient_web', 'phone'],
        ['patient_web', 'code'],
        ['console', 'phone'],
        ['admin', 'code'],
    ] as const)(
        '%s %s step has one h1, main#main and no axe violation',
        async (surface, step) => {
            const { container } = renderKit(
                <SignInScreen
                    {...signIn({
                        surface,
                        step,
                        phoneMasked: step === 'code' ? '*******678' : null,
                        devMessagesUrl: '/dev/messages',
                    })}
                />,
                { locale },
            );

            expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(
                1,
            );
            expect(screen.getByRole('main')).toHaveAttribute('id', 'main');
            await expectNoAxeViolations(container);
        },
    );

    it('second step and set PIN have no axe violation', async () => {
        const first = renderKit(<SecondStepScreen {...secondStep()} />, {
            locale,
        });
        await expectNoAxeViolations(first.container);
        first.unmount();

        const second = renderKit(
            <SetPinScreen
                surface="admin"
                pinLength={6}
                problem={null}
                actions={{ submit: '/admin/pin', cancel: '/admin/cancel' }}
            />,
            { locale },
        );
        await expectNoAxeViolations(second.container);
    });
});

describe('SignInScreen: phone step', () => {
    it('sends the E.164 number to actions.sendCode', async () => {
        const user = userEvent.setup();
        renderKit(<SignInScreen {...signIn()} />);

        await user.type(
            screen.getByRole('textbox', { name: /Phone number/ }),
            '01712345678',
        );
        await user.click(screen.getByRole('button', { name: 'Send code' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/sign-in/code');
        expect(post.mock.calls[0]?.[1]).toEqual({ phone: '+8801712345678' });
    });

    it('does not send an unreadable number and says why', async () => {
        const user = userEvent.setup();
        renderKit(<SignInScreen {...signIn()} />);

        await user.type(
            screen.getByRole('textbox', { name: /Phone number/ }),
            '12',
        );
        await user.click(screen.getByRole('button', { name: 'Send code' }));

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByRole('textbox', { name: /Phone number/ }),
        ).toHaveAttribute('aria-invalid', 'true');
    });

    it('shows the server field error in the error summary and on the field', () => {
        setPageProps({ errors: { phone: 'Enter a Bangladesh mobile number' } });
        renderKit(<SignInScreen {...signIn()} />);

        const summary = screen.getByRole('alert');
        expect(
            within(summary).getByRole('link', {
                name: 'Enter a Bangladesh mobile number',
            }),
        ).toHaveAttribute('href', '#phone');
    });

    it('patient: says new accounts use the same steps and links Forgot PIN', () => {
        renderKit(<SignInScreen {...signIn()} />);

        expect(
            screen.getByRole('heading', {
                level: 1,
                name: 'Sign in or create an account',
            }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Forgot PIN?' }),
        ).toHaveAttribute('href', '/app/pin/forgot');
    });

    it('staff surfaces: no password, no Forgot PIN, the surface title', () => {
        renderKit(
            <SignInScreen
                {...signIn({
                    surface: 'admin',
                    actions: { ...signIn().actions, forgotPin: null },
                })}
            />,
        );

        expect(
            screen.getByRole('heading', { name: 'Sign in to the admin panel' }),
        ).toBeInTheDocument();
        expect(screen.queryByText('Forgot PIN?')).toBeNull();
        expect(document.querySelector('input[type="password"]')).toBeNull();
        expect(screen.getByText(/There is no password/)).toBeInTheDocument();
    });

    it('shows the notice carried from the last page', () => {
        renderKit(<SignInScreen {...signIn({ notice: 'signed_out_idle' })} />, {
            locale: 'bn',
        });

        expect(
            screen.getByText(
                'অনেকক্ষণ পেজটি ব্যবহার না হওয়ায় আপনাকে সাইন আউট করা হয়েছে।',
            ),
        ).toBeInTheDocument();
    });
});

it.each([
    [
        'en',
        'You were signed out, so your last step was not done. Please sign in and do it again.',
    ],
    [
        'bn',
        'আপনি সাইন আউট হয়ে গিয়েছিলেন, তাই আপনার শেষ কাজটি হয়নি। সাইন ইন করে আবার করুন।',
    ],
] as const)(
    'SignInScreen says that the last step was not done, %s',
    (locale, words) => {
        renderKit(
            <SignInScreen {...signIn({ notice: 'signed_out_unsaved' })} />,
            { locale },
        );

        expect(screen.getByText(words)).toBeInTheDocument();
    },
);

describe('SignInScreen: code step', () => {
    const codeProps = () =>
        signIn({
            step: 'code',
            phoneMasked: '*******678',
            resendAfterSeconds: 30,
        });

    it('says the code was sent in a live region with the masked number only', () => {
        renderKit(<SignInScreen {...codeProps()} />);

        const status = screen
            .getAllByRole('status')
            .find((node) => node.textContent?.includes('*******678'));
        expect(status).toHaveAttribute('aria-live', 'polite');
        expect(status).toHaveTextContent(
            'If this number can sign in here, we sent a code: *******678',
        );
    });

    it('says that many people ask for codes only when the server says so', () => {
        const words = /Many people are asking for codes just now/;
        const { unmount } = renderKit(<SignInScreen {...codeProps()} />);
        expect(screen.queryByText(words)).not.toBeInTheDocument();
        unmount();

        renderKit(<SignInScreen {...codeProps()} manyAskForCodes />);
        expect(screen.getByText(words)).toHaveTextContent(
            'In danger call 999.',
        );
    });

    it('posts the 6 digits to actions.verifyCode when the boxes are full', async () => {
        const user = userEvent.setup();
        renderKit(<SignInScreen {...codeProps()} />);

        await user.type(
            screen.getByRole('textbox', { name: /Enter the 6-digit code/ }),
            '123456',
        );

        expect(post).toHaveBeenCalledWith(
            '/app/sign-in/verify',
            { code: '123456' },
            expect.any(Object),
        );
    });

    it('blocks resend until the timer ends, then resends without a phone in the body', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const user = userEvent.setup({
            advanceTimers: vi.advanceTimersByTime,
        });
        renderKit(<SignInScreen {...codeProps()} />);

        const resend = screen.getByRole('button', {
            name: 'Resend code in 30 seconds',
        });
        expect(resend).toBeDisabled();

        for (let second = 0; second < 30; second += 1) {
            await act(async () => {
                vi.advanceTimersByTime(1000);
            });
        }
        await user.click(screen.getByRole('button', { name: 'Resend code' }));

        expect(post).toHaveBeenCalledWith(
            '/app/sign-in/code',
            { resend: true },
            expect.any(Object),
        );
    });

    it('change number posts to its own URL', async () => {
        const user = userEvent.setup();
        renderKit(<SignInScreen {...codeProps()} />);

        await user.click(screen.getByRole('button', { name: 'Change number' }));

        expect(post.mock.calls[0]?.[0]).toBe('/app/sign-in/change');
    });

    it('shows the message log link only when the server sends one', () => {
        const { unmount } = renderKit(<SignInScreen {...codeProps()} />);
        expect(screen.queryByText('Open the message log')).toBeNull();
        unmount();

        renderKit(
            <SignInScreen
                {...signIn({
                    step: 'code',
                    phoneMasked: '*******678',
                    devMessagesUrl: '/dev/messages',
                })}
            />,
        );
        expect(
            screen.getByRole('link', { name: /Open the message log/ }),
        ).toHaveAttribute('href', '/dev/messages');
        expect(
            screen.getByText('Testing: the code is in the message log'),
        ).toBeInTheDocument();
    });

    it('R3: tries left show on the patient surface only', () => {
        const problem = { code: 'code_invalid', triesLeft: 2 };
        const { unmount } = renderKit(
            <SignInScreen {...codeProps()} problem={problem} />,
        );
        // At the boxes (red) and in the screen-reader alert.
        expect(
            screen.getAllByText(
                'This code is wrong or has expired. 2 tries left',
            ),
        ).toHaveLength(2);
        expect(
            screen.getByLabelText(/Enter the 6-digit code/, {
                selector: 'input',
            }),
        ).toHaveAttribute('aria-invalid', 'true');
        unmount();

        renderKit(
            <SignInScreen
                {...codeProps()}
                surface="console"
                problem={problem}
            />,
        );
        expect(
            screen.getAllByText('This code is wrong or has expired.'),
        ).toHaveLength(2);
        expect(screen.queryByText(/tries left/)).toBeNull();
    });
});

describe('SignInScreen: choose account (R24)', () => {
    it('posts the chosen kind to actions.chooseAccount', async () => {
        const user = userEvent.setup();
        renderKit(
            <SignInScreen
                {...signIn({
                    surface: 'admin',
                    step: 'choose_account',
                    accounts: [
                        { kind: 'staff', label: 'Operations' },
                        { kind: 'partner', label: 'Lab partner' },
                    ],
                    actions: {
                        ...signIn().actions,
                        chooseAccount: '/admin/sign-in/account',
                        forgotPin: null,
                    },
                })}
            />,
        );

        await user.click(screen.getByRole('radio', { name: /Lab partner/ }));
        await user.click(screen.getByRole('button', { name: 'Continue' }));

        expect(post).toHaveBeenCalledWith(
            '/admin/sign-in/account',
            { kind: 'partner' },
            expect.any(Object),
        );
    });
});

describe('SecondStepScreen', () => {
    it('PIN: a masked 6-digit field, posts { pin }', async () => {
        const user = userEvent.setup();
        renderKit(<SecondStepScreen {...secondStep()} />);

        const field = screen.getByLabelText(/Enter your PIN/, {
            selector: 'input',
        });
        expect(field).toHaveAttribute('type', 'password');
        await user.type(field, '482913');
        await user.click(screen.getByRole('button', { name: 'Continue' }));

        expect(post).toHaveBeenCalledWith(
            '/console/sign-in/second-step',
            { pin: '482913' },
            expect.any(Object),
        );
    });

    it('R1: staff and doctors never see Forgot PIN; they are told to ask an admin', () => {
        renderKit(
            <SecondStepScreen
                {...secondStep({
                    actions: {
                        ...secondStep().actions,
                        forgotPin: '/should/not/show',
                    },
                })}
            />,
        );

        expect(screen.queryByText('Forgot PIN?')).toBeNull();
        expect(
            screen.getByText(/Ask an admin to reset your second step/),
        ).toBeInTheDocument();
    });

    it('patient: the new-browser reason and Forgot PIN', () => {
        renderKit(
            <SecondStepScreen
                {...secondStep({
                    surface: 'patient_web',
                    actions: {
                        submit: '/app/sign-in/second-step',
                        forgotPin: '/app/pin/forgot',
                        cancel: '/app/sign-in/cancel',
                    },
                })}
            />,
        );

        expect(
            screen.getByText(/This browser is new to your account/),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Forgot PIN?' }),
        ).toHaveAttribute('href', '/app/pin/forgot');
    });

    it('R6: a TOTP user sees no PIN field and can use a recovery code', async () => {
        const user = userEvent.setup();
        renderKit(
            <SecondStepScreen
                {...secondStep({ method: 'totp', recoveryAllowed: true })}
            />,
        );

        expect(document.querySelector('input[type="password"]')).toBeNull();
        expect(screen.queryByText('Enter your PIN')).toBeNull();
        expect(
            screen.getByRole('textbox', { name: /Authenticator app code/ }),
        ).toBeInTheDocument();

        await user.click(
            screen.getByRole('button', { name: 'Use a recovery code' }),
        );
        await user.type(
            screen.getByRole('textbox', { name: /Recovery code/ }),
            'ABCDE-FGHJK',
        );
        // A code (authenticator or recovery) is verified (DC-01, AD-01).
        await user.click(screen.getByRole('button', { name: 'Verify' }));

        expect(post).toHaveBeenCalledWith(
            '/console/sign-in/second-step',
            { recovery_code: 'ABCDE-FGHJK' },
            expect.any(Object),
        );
    });

    it('locked: shows the minutes and disables the form', () => {
        renderKit(
            <SecondStepScreen
                {...secondStep({
                    state: 'locked',
                    problem: { code: 'pin_locked', minutes: 15 },
                })}
            />,
        );

        expect(
            screen.getByText('Account locked for 15 minutes.'),
        ).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Continue' })).toBeDisabled();
    });

    it('ask_admin: hides the form and says to ask an admin', () => {
        renderKit(<SecondStepScreen {...secondStep({ state: 'ask_admin' })} />);

        expect(
            screen.getByRole('heading', {
                level: 1,
                name: 'Ask an admin to reset your second step.',
            }),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Continue' })).toBeNull();
    });

    it('start again posts to actions.cancel', async () => {
        const user = userEvent.setup();
        renderKit(<SecondStepScreen {...secondStep()} />);

        await user.click(screen.getByRole('button', { name: 'Start again' }));

        expect(post.mock.calls[0]?.[0]).toBe('/console/sign-in/cancel');
    });
});

describe('SetPinScreen', () => {
    const props: SetPinPageProps = {
        surface: 'console',
        pinLength: 6,
        problem: null,
        actions: { submit: '/console/pin', cancel: '/console/cancel' },
    };

    it('refuses two different PINs before sending', async () => {
        const user = userEvent.setup();
        renderKit(<SetPinScreen {...props} />);

        await user.type(
            screen.getByLabelText(/Set a 6-digit PIN/, { selector: 'input' }),
            '482913',
        );
        await user.type(
            screen.getByLabelText(/Type the PIN again/, { selector: 'input' }),
            '482914',
        );
        await user.click(screen.getByRole('button', { name: 'Save PIN' }));

        expect(post).not.toHaveBeenCalled();
        expect(screen.getByRole('alert')).toHaveTextContent(
            'The two PINs do not match',
        );
        // The list of problems has the cursor only for a moment: it goes on to the first field, which is empty again.
        await waitFor(() =>
            expect(
                screen.getByLabelText(/Set a 6-digit PIN/, {
                    selector: 'input',
                }),
            ).toHaveFocus(),
        );
    });

    it('posts { pin, pin_confirmation }', async () => {
        const user = userEvent.setup();
        renderKit(<SetPinScreen {...props} />);

        await user.type(
            screen.getByLabelText(/Set a 6-digit PIN/, { selector: 'input' }),
            '482913',
        );
        await user.type(
            screen.getByLabelText(/Type the PIN again/, { selector: 'input' }),
            '482913',
        );
        await user.click(screen.getByRole('button', { name: 'Save PIN' }));

        expect(post).toHaveBeenCalledWith(
            '/console/pin',
            { pin: '482913', pin_confirmation: '482913' },
            expect.any(Object),
        );
    });
});

describe('problemText', () => {
    it('says a long wait after a PIN reset in hours, rounded up, and a short one in minutes', () => {
        const words = (minutes: number) =>
            problemText((key, values) => `${key} ${JSON.stringify(values)}`, {
                code: 'cooloff_active',
                minutes,
            });

        expect(words(1440)).toBe('auth_errors.cooloff_active_hours {"h":24}');
        expect(words(121)).toBe('auth_errors.cooloff_active_hours {"h":3}');
        expect(words(120)).toBe('auth_errors.cooloff_active {"m":120}');
    });

    const t = (key: string, values: Record<string, string | number> = {}) =>
        `${key}${JSON.stringify(values)}`;

    it('falls back to the general sentence for an unknown code', () => {
        const echo = (key: string) => key;

        expect(problemText(echo, { code: 'no_such_code' })).toBe(
            'auth.problem.generic',
        );
    });

    it('says "try again later" for a lock without minutes', () => {
        expect(problemText(t, { code: 'pin_locked', minutes: null })).toBe(
            'auth.problem.locked_later{}',
        );
    });
});
