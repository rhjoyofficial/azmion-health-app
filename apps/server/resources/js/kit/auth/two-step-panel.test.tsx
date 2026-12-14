// The security page body (plan-WP-07 decisions 13 to 18, 25, 38, CR-05, R6): "Required by your
// role" and no off switch for staff; off asks the current second step; on asks a fresh code and
// the PIN; TOTP users are never asked the PIN; authenticator, recovery codes, PIN and phone
// change; everything through the step-up aware sender. Both languages, Light and Night.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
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
import type { SecurityPageProps, TwoStepStatus } from '@/types/auth-pages';
import { SecuritySettings, TwoStepPanel } from './two-step-panel';

// The router methods are vi.fn() mocks (kit/test/setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const actions: SecurityPageProps['actions'] = {
    disableTwoStep: '/s/two-step/disable',
    enableTwoStep: '/s/two-step/enable',
    enableTwoStepCode: '/s/two-step/enable/code',
    changePin: '/s/pin',
    revokeDevice: { d1: '/s/devices/d1' },
    signOutOthers: '/s/devices/sign-out-others',
    startPhoneChange: '/s/phone',
    totpStart: '/s/totp',
    totpConfirm: '/s/totp/confirm',
    recoveryCodes: '/s/recovery-codes',
    stepUp: '/s/step-up',
};

function status(extra: Partial<TwoStepStatus> = {}): TwoStepStatus {
    return {
        enabled: true,
        method: 'pin',
        mayDisable: true,
        totpAvailable: false,
        totpRecommended: false,
        recoveryCodesLeft: null,
        ...extra,
    };
}

function security(extra: Partial<SecurityPageProps> = {}): SecurityPageProps {
    return {
        surface: 'patient_web',
        phoneMasked: '*******678',
        twoStep: status(),
        devices: [
            {
                id: 'd1',
                name: 'Chrome on Windows',
                app: 'web',
                platform: 'web',
                isThisDevice: true,
                state: 'signed_in',
                lastSeenAt: '2026-12-15T04:00:00Z',
                signedInAt: '2026-12-15T03:55:00Z',
                ipMasked: null,
            },
        ],
        stepUpMinutes: 10,
        recoveryCodes: null,
        totpEnrolment: null,
        problem: null,
        actions,
        ...extra,
    };
}

const run = vi.fn();

function panel(twoStep: TwoStepStatus, extra: Partial<SecurityPageProps> = {}) {
    return renderKit(
        <main>
            <TwoStepPanel
                twoStep={twoStep}
                phoneMasked="*******678"
                actions={actions}
                totpEnrolment={extra.totpEnrolment ?? null}
                run={run}
            />
        </main>,
    );
}

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

afterEach(() => {
    document.documentElement.classList.remove('dark');
});

describe.each([
    ['en', 'light'],
    ['bn', 'night'],
] as const)('SecuritySettings, %s, %s', (locale, theme) => {
    it.each([
        ['patient', security()],
        [
            'staff with TOTP and fresh recovery codes',
            security({
                surface: 'admin',
                twoStep: status({
                    method: 'totp',
                    mayDisable: false,
                    totpAvailable: true,
                    recoveryCodesLeft: 7,
                }),
                recoveryCodes: ['ABCDE-FGHJK', 'BCDEF-GHJKM'],
            }),
        ],
    ])('%s: no axe violation', async (_name, props) => {
        if (theme === 'night') {
            document.documentElement.classList.add('dark');
        }

        const { container } = renderKit(
            <main>
                <SecuritySettings {...props} />
            </main>,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});

describe('TwoStepPanel: CR-05', () => {
    it('staff: "Required by your role", no switch at all', () => {
        panel(status({ mayDisable: false }));

        expect(screen.getByText('Required by your role')).toBeInTheDocument();
        expect(screen.queryByRole('switch')).toBeNull();
    });

    it('a patient may turn it off: the switch is there and on', () => {
        panel(status());

        expect(
            screen.getByRole('switch', { name: /Two-step sign-in/ }),
        ).toBeChecked();
        expect(screen.queryByText('Required by your role')).toBeNull();
    });
});

describe('TwoStepPanel: turning off and on', () => {
    it('off asks the PIN and sends it to actions.disableTwoStep', async () => {
        const user = userEvent.setup();
        panel(status());

        await user.click(screen.getByRole('switch', { name: /Two-step/ }));
        const dialog = screen.getByRole('alertdialog', {
            name: 'Turn off two-step sign-in?',
        });
        await user.type(
            within(dialog).getByLabelText(/Enter your PIN/, {
                selector: 'input',
            }),
            '482913',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Turn off' }),
        );

        expect(run).toHaveBeenCalledWith(
            {
                method: 'post',
                url: '/s/two-step/disable',
                data: { pin: '482913' },
            },
            expect.any(Object),
        );
    });

    it('R6: a TOTP user turning off is asked the authenticator code, not the PIN', async () => {
        const user = userEvent.setup();
        panel(status({ method: 'totp' }));

        await user.click(screen.getByRole('switch', { name: /Two-step/ }));
        const dialog = screen.getByRole('alertdialog');
        expect(dialog.querySelector('input[type="password"]')).toBeNull();
        await user.type(
            within(dialog).getByRole('textbox', {
                name: /Authenticator app code/,
            }),
            '654321',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Turn off' }),
        );

        expect(run.mock.calls[0]?.[0]).toEqual({
            method: 'post',
            url: '/s/two-step/disable',
            data: { code: '654321' },
        });
    });

    it('on sends a fresh code first, then the code and the PIN (FL-04)', async () => {
        const user = userEvent.setup();
        panel(status({ enabled: false }));

        await user.click(screen.getByRole('switch', { name: /Two-step/ }));
        expect(post.mock.calls[0]?.[0]).toBe('/s/two-step/enable/code');

        const dialog = screen.getByRole('alertdialog', {
            name: 'Turn on two-step sign-in',
        });
        expect(dialog).toHaveTextContent('*******678');
        await user.type(
            within(dialog).getByRole('textbox', { name: /6-digit code/ }),
            '111222',
        );
        await user.type(
            within(dialog).getByLabelText(/Enter your PIN/, {
                selector: 'input',
            }),
            '482913',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Turn on' }),
        );

        expect(run.mock.calls[0]?.[0]).toEqual({
            method: 'post',
            url: '/s/two-step/enable',
            data: { code: '111222', pin: '482913' },
        });
    });
});

describe('TwoStepPanel: authenticator and recovery codes', () => {
    it('recommends the app to ADM and FIN and starts an enrolment', async () => {
        const user = userEvent.setup();
        panel(status({ totpAvailable: true, totpRecommended: true }));

        expect(
            screen.getByText('An authenticator app is safer for your role'),
        ).toBeInTheDocument();
        await user.click(
            screen.getByRole('button', { name: 'Set up an authenticator app' }),
        );

        expect(run.mock.calls[0]?.[0]).toEqual({
            method: 'post',
            url: '/s/totp',
        });
    });

    it('confirms an open enrolment with the code', async () => {
        const user = userEvent.setup();
        panel(status({ totpAvailable: true }), {
            totpEnrolment: {
                qrDataUri: 'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=',
                secretText: 'ABCD EFGH',
                issuer: 'Dorodi',
                accountLabel: '*******678',
            },
        });

        await user.type(
            screen.getByRole('textbox', { name: /Authenticator app code/ }),
            '135790',
        );
        await user.click(
            screen.getByRole('button', { name: 'Confirm the app' }),
        );

        expect(run.mock.calls[0]?.[0]).toEqual({
            method: 'post',
            url: '/s/totp/confirm',
            data: { code: '135790' },
        });
    });

    it('counts the recovery codes left and makes new ones after a confirm', async () => {
        const user = userEvent.setup();
        panel(status({ method: 'totp', recoveryCodesLeft: 1 }));

        expect(screen.getByText('1 recovery code left')).toBeInTheDocument();
        await user.click(
            screen.getByRole('button', { name: 'Make new recovery codes' }),
        );
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Make new recovery codes',
            }),
        );

        expect(run.mock.calls[0]?.[0]).toEqual({
            method: 'post',
            url: '/s/recovery-codes',
        });
    });
});

describe('SecuritySettings', () => {
    it('changes the PIN with a PUT of the current and the new PIN twice', async () => {
        const user = userEvent.setup();
        renderKit(<SecuritySettings {...security()} />);

        await user.click(screen.getByRole('button', { name: 'Change PIN' }));
        await user.type(
            screen.getByLabelText(/Enter your PIN/, { selector: 'input' }),
            '482913',
        );
        await user.type(
            screen.getByLabelText(/New 6-digit PIN/, { selector: 'input' }),
            '739164',
        );
        await user.type(
            screen.getByLabelText(/Type the PIN again/, { selector: 'input' }),
            '739164',
        );
        await user.click(screen.getByRole('button', { name: 'Save PIN' }));

        expect(visit).toHaveBeenCalledWith(
            '/s/pin',
            expect.objectContaining({
                method: 'put',
                data: {
                    current_pin: '482913',
                    pin: '739164',
                    pin_confirmation: '739164',
                },
            }),
        );
    });

    it('starts a phone change with the new E.164 number', async () => {
        const user = userEvent.setup();
        renderKit(<SecuritySettings {...security()} />);

        await user.click(
            screen.getByRole('button', { name: 'Change phone number' }),
        );
        await user.type(
            screen.getByRole('textbox', { name: /New phone number/ }),
            '01812345678',
        );
        await user.click(screen.getByRole('button', { name: 'Send code' }));

        expect(post).toHaveBeenCalledWith(
            '/s/phone',
            { phone: '+8801812345678' },
            expect.any(Object),
        );
    });

    it('confirms a phone change with both codes (decision 38)', async () => {
        const user = userEvent.setup();
        renderKit(
            <SecuritySettings
                {...security()}
                phoneChange={{
                    oldPhoneMasked: '*******678',
                    newPhoneMasked: '*******999',
                    codeLength: 6,
                    problem: null,
                    actions: {
                        confirm: '/s/phone/t1/confirm',
                        cancel: '/s/phone/cancel',
                    },
                }}
            />,
        );

        await user.type(
            screen.getByRole('textbox', { name: /current number \*{7}678/ }),
            '111111',
        );
        await user.type(
            screen.getByRole('textbox', { name: /new number \*{7}999/ }),
            '222222',
        );
        await user.click(screen.getByRole('button', { name: 'Change number' }));

        expect(post).toHaveBeenCalledWith(
            '/s/phone/t1/confirm',
            { old_code: '111111', new_code: '222222' },
            expect.any(Object),
        );
    });

    it('a step-up request from the server opens the dialog and re-sends the action', async () => {
        const user = userEvent.setup();
        renderKit(<SecuritySettings {...security()} />);

        await user.click(
            screen.getByRole('button', { name: 'Change phone number' }),
        );
        await user.type(
            screen.getByRole('textbox', { name: /New phone number/ }),
            '01812345678',
        );
        await user.click(screen.getByRole('button', { name: 'Send code' }));
        const first = post.mock.calls[0]?.[2] as {
            onSuccess: (page: Page) => void;
        };
        act(() =>
            first.onSuccess({
                props: { errors: {}, problem: { code: 'step_up_required' } },
            } as unknown as Page),
        );

        const dialog = await screen.findByRole('alertdialog', {
            name: 'Confirm it is you',
        });
        await user.type(
            dialog.querySelector('input') as HTMLInputElement,
            '482913',
        );
        expect(post.mock.calls[1]?.[0]).toBe('/s/step-up');
        const second = post.mock.calls[1]?.[2] as {
            onSuccess: (page: Page) => void;
        };
        act(() =>
            second.onSuccess({
                props: { errors: {}, problem: null },
            } as unknown as Page),
        );

        expect(post.mock.calls[2]?.[0]).toBe('/s/phone');
        expect(post.mock.calls[2]?.[1]).toEqual({ phone: '+8801812345678' });
    });

    it('shows a server problem, but never the step-up request itself', () => {
        const { unmount } = renderKit(
            <SecuritySettings
                {...security({
                    problem: { code: 'two_step_required_by_role' },
                })}
            />,
        );
        expect(
            screen.getByText('Two-step sign-in is required by your role.'),
        ).toBeInTheDocument();
        unmount();

        renderKit(
            <SecuritySettings
                {...security({ problem: { code: 'step_up_required' } })}
            />,
        );
        expect(screen.queryByText('Confirm it is you to continue.')).toBeNull();
    });
});

describe('TwoStepPanel: back to the PIN (decision 13, switchToPin)', () => {
    it('a TOTP user goes back to the PIN with the current authenticator code', async () => {
        const user = userEvent.setup();
        renderKit(
            <main>
                <TwoStepPanel
                    twoStep={status({ method: 'totp', recoveryCodesLeft: 8 })}
                    phoneMasked="*******678"
                    actions={{
                        ...actions,
                        switchToPin: '/s/second-step-method',
                    }}
                    totpEnrolment={null}
                    run={run}
                />
            </main>,
        );

        await user.click(
            screen.getByRole('button', { name: 'Use my PIN instead' }),
        );
        const dialog = screen.getByRole('alertdialog', {
            name: 'Go back to the PIN?',
        });
        expect(dialog.querySelector('input[type="password"]')).toBeNull();
        await user.type(
            within(dialog).getByRole('textbox', {
                name: /Authenticator app code/,
            }),
            '135790',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Use my PIN instead' }),
        );

        expect(run.mock.calls[0]?.[0]).toEqual({
            method: 'post',
            url: '/s/second-step-method',
            data: { method: 'pin', code: '135790' },
        });
    });

    it('no button for a PIN user, nor without the action', () => {
        panel(status({ method: 'pin', totpAvailable: true }));
        expect(
            screen.queryByRole('button', { name: 'Use my PIN instead' }),
        ).toBeNull();
        panel(status({ method: 'totp', recoveryCodesLeft: 8 }));
        expect(
            screen.queryByRole('button', { name: 'Use my PIN instead' }),
        ).toBeNull();
    });
});
