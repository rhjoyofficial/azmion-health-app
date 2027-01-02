// Finding 41 of the walk (2 Jan 2027), on every page with a code or a PIN: a wrong one is sent and refused, somebody taps the field and
// types the right one, and exactly that is sent. Before, the field kept five digits of the wrong one and nobody could see it.
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { UserEvent } from '@testing-library/user-event';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    SecondStepScreen,
    SetPinScreen,
    SignInScreen,
} from '@/kit/auth/code-step';
import { useStepUp } from '@/kit/auth/step-up-dialog';
import { SecuritySettings } from '@/kit/auth/two-step-panel';
import { WithdrawApplication } from '@/kit/doctors/withdraw-application';
import { lastWrite } from '@/kit/test/accounts-admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { playVisit } from '@/kit/test/visit-events';
import type {
    AuthProblem,
    SecurityPageProps,
    TwoStepStatus,
} from '@/types/auth-pages';
import HelpAPatient from './admin/hw/index';
import { agree, steps } from './admin/hw/samples';
import AlarmPhones from './admin/support/alarm-phones';
import SignUpAccount from './console/sign-up/account';
import SignUpStart from './console/sign-up/start';
import Invitations from './patient/account/invitations';
import ForgotPin from './patient/auth/forgot-pin';
import LostNumber from './patient/auth/lost-number';
import SignUpDetails from './patient/auth/sign-up-details';
import CallCode from './patient/calls/code';

const WRONG = '999992';
// It begins with the digit the wrong one ended with: the browser sees no change in that.
const RIGHT = '274913';
const phoneMasked = '*******678';
const words = 'This is wrong.';

const problemOf = (code: string): AuthProblem => ({
    code,
    minutes: null,
    triesLeft: 2,
});

type Case = {
    name: string;
    /** The page; `problem` only when the server answers this page with one. */
    ui: (problem: AuthProblem | null) => ReactElement;
    before?: (user: UserEvent) => Promise<void>;
    /** The button that sends; left out: the last digit sends it. */
    send?: string;
    kind?: 'post' | 'visit';
    /** How the server says no. */
    problem?: string;
    errors?: Record<string, string>;
    sent: Record<string, unknown>;
};

const codes = {
    codeLength: 6,
    resendAfterSeconds: 0,
    devMessagesUrl: null,
} as const;

const security = (
    twoStep: Partial<TwoStepStatus> = {},
    extra: Partial<SecurityPageProps> = {},
): SecurityPageProps => ({
    surface: 'patient_web',
    phoneMasked,
    twoStep: {
        enabled: true,
        method: 'pin',
        mayDisable: true,
        totpAvailable: false,
        totpRecommended: false,
        recoveryCodesLeft: null,
        ...twoStep,
    },
    devices: [],
    stepUpMinutes: 10,
    recoveryCodes: null,
    totpEnrolment: null,
    problem: null,
    actions: {
        disableTwoStep: '/s/two-step/disable',
        enableTwoStep: '/s/two-step/enable',
        enableTwoStepCode: '/s/two-step/enable/code',
        changePin: '/s/pin',
        revokeDevice: {},
        signOutOthers: '/s/devices/sign-out-others',
        startPhoneChange: '/s/phone',
        totpStart: '/s/totp',
        totpConfirm: '/s/totp/confirm',
        recoveryCodes: '/s/recovery-codes',
        stepUp: '/s/step-up',
    },
    ...extra,
});

const press = (key: string) => async (user: UserEvent) =>
    user.click(screen.getByRole('button', { name: w('en', key) }));

function Dangerous() {
    const { run, dialog } = useStepUp({
        stepUpUrl: '/step-up',
        method: 'pin',
        stepUpMinutes: 10,
    });

    return (
        <>
            <button
                type="button"
                onClick={() => run({ method: 'post', url: '/delete' })}
            >
                Delete
            </button>
            {dialog}
        </>
    );
}

const cases: Case[] = [
    {
        name: 'the sign-in of a patient, the code',
        ui: (problem) => (
            <SignInScreen
                surface="patient_web"
                step="code"
                phoneMasked={phoneMasked}
                {...codes}
                codeValidMinutes={5}
                problem={problem}
                accounts={null}
                notice={null}
                actions={{
                    sendCode: '/c',
                    verifyCode: '/v',
                    changeNumber: '/n',
                    chooseAccount: null,
                    forgotPin: '/f',
                }}
            />
        ),
        problem: 'code_invalid',
        sent: { code: RIGHT },
    },
    ...(['patient_web', 'console', 'admin'] as const).map((surface): Case => ({
        name: `the second step with the PIN, ${surface}`,
        ui: (problem) => (
            <SecondStepScreen
                surface={surface}
                method="pin"
                recoveryAllowed={false}
                phoneMasked={phoneMasked}
                problem={problem}
                state="ready"
                actions={{ submit: '/s', forgotPin: null, cancel: '/x' }}
            />
        ),
        send: w('en', 'auth.continue'),
        problem: 'pin_invalid',
        sent: { pin: RIGHT },
    })),
    {
        name: 'the second step with the code of an app',
        ui: (problem) => (
            <SecondStepScreen
                surface="admin"
                method="totp"
                recoveryAllowed
                phoneMasked={phoneMasked}
                problem={problem}
                state="ready"
                actions={{ submit: '/s', forgotPin: null, cancel: '/x' }}
            />
        ),
        send: w('en', 'auth.verify'),
        problem: 'totp_invalid',
        sent: { code: RIGHT },
    },
    {
        name: 'the first PIN of a doctor or of staff',
        ui: (problem) => (
            <SetPinScreen
                surface="console"
                pinLength={6}
                problem={problem}
                actions={{ submit: '/p', cancel: '/x' }}
            />
        ),
        send: w('en', 'auth.save_pin'),
        errors: { pin: words },
        sent: { pin: RIGHT, pin_confirmation: RIGHT },
    },
    ...(['code', 'new_pin'] as const).map((step): Case => ({
        name: `a forgotten PIN, ${step}`,
        ui: (problem) => (
            <ForgotPin
                step={step}
                phoneMasked={phoneMasked}
                {...codes}
                pinLength={6}
                problem={problem}
                actions={{
                    sendCode: '/c',
                    verifyCode: '/v',
                    setPin: '/p',
                    signIn: '/i',
                }}
            />
        ),
        ...(step === 'code'
            ? { problem: 'code_invalid', sent: { code: RIGHT } }
            : {
                  send: w('en', 'auth.save_pin'),
                  errors: { pin: words },
                  sent: { pin: RIGHT, pin_confirmation: RIGHT },
              }),
    })),
    {
        name: 'the sign-up of a patient',
        ui: (problem) => (
            <SignUpDetails
                phoneMasked={phoneMasked}
                ownAccountAge={18}
                districts={[{ id: 'd1', name: 'Barguna' }]}
                upazilas={[{ id: 'u1', districtId: 'd1', name: 'Amtali' }]}
                sexes={['female', 'male', 'other']}
                languages={['bn', 'en']}
                pinLength={6}
                takesInvites={false}
                problem={problem}
                actions={{ submit: '/d', back: '/b' }}
            />
        ),
        before: async (user) => {
            await user.type(
                screen.getByRole('textbox', { name: /Full name/ }),
                'Morium',
            );
            await user.type(
                screen.getByRole('textbox', { name: /Date of birth/ }),
                '15/01/1990',
            );
            await user.click(screen.getByRole('radio', { name: 'Female' }));
            await user.selectOptions(
                screen.getByRole('combobox', { name: /District/ }),
                'd1',
            );
            await user.selectOptions(
                screen.getByRole('combobox', { name: /Upazila/ }),
                'u1',
            );
        },
        send: w('en', 'auth.create_account'),
        errors: { pin: words },
        sent: { name: 'Morium', pin: RIGHT, pin_confirmation: RIGHT },
    },
    {
        name: 'the sign-up of a doctor, the code',
        ui: (problem) => (
            <SignUpStart
                isOpen
                step="code"
                documentsNeeded={[]}
                phoneMasked={phoneMasked}
                {...codes}
                problem={problem}
                actions={{ sendCode: '/c', verifyCode: '/v', signIn: '/i' }}
            />
        ),
        problem: 'code_invalid',
        sent: { code: RIGHT },
    },
    {
        name: 'the sign-up of a doctor, the PIN',
        ui: (problem) => (
            <SignUpAccount
                phoneMasked={phoneMasked}
                sexes={['female', 'male', 'other']}
                languages={['bn', 'en']}
                pinLength={6}
                problem={problem}
                actions={{ submit: '/a', cancel: '/x' }}
            />
        ),
        before: async (user) => {
            await user.type(
                screen.getByRole('textbox', { name: /Full name|Name/ }),
                'Nasrin',
            );
            await user.click(screen.getByRole('radio', { name: 'Female' }));
            await user.click(screen.getByRole('checkbox', { name: 'Bangla' }));
            await user.type(
                screen.getByRole('textbox', { name: /BMDC/ }),
                'SAMPLE-90210',
            );
        },
        send: w('en', 'auth.create_account'),
        errors: { pin: words },
        sent: { pin: RIGHT, pin_confirmation: RIGHT },
    },
    {
        name: 'the change of the PIN',
        ui: () => <SecuritySettings {...security()} />,
        before: press('auth.pin.change'),
        send: w('en', 'auth.save_pin'),
        kind: 'visit',
        errors: { current_pin: words, pin: words },
        sent: { current_pin: RIGHT, pin: RIGHT, pin_confirmation: RIGHT },
    },
    {
        name: 'the change of the phone number',
        ui: () => (
            <SecuritySettings
                {...security(
                    {},
                    {
                        phoneChange: {
                            oldPhoneMasked: '*******678',
                            newPhoneMasked: '*******321',
                            codeLength: 6,
                            problem: null,
                            actions: { confirm: '/s/phone/ok', cancel: '/x' },
                        },
                    },
                )}
            />
        ),
        send: w('en', 'auth.phone.confirm'),
        errors: { old_code: words, new_code: words },
        sent: { old_code: RIGHT, new_code: RIGHT },
    },
    {
        name: 'turning the second step off',
        ui: () => <SecuritySettings {...security()} />,
        before: async (user) => user.click(screen.getByRole('switch')),
        send: w('en', 'auth.two_step.off_confirm'),
        errors: { pin: words },
        sent: { pin: RIGHT },
    },
    {
        name: 'turning the second step on',
        ui: () => <SecuritySettings {...security({ enabled: false })} />,
        before: async (user) => {
            await user.click(screen.getByRole('switch'));
            // The code is on its way: only then the dialog opens.
            act(() => lastWrite('post').onSuccess?.({ props: {} }));
        },
        send: w('en', 'auth.two_step.on_confirm'),
        errors: { code: words, pin: words },
        sent: { code: RIGHT, pin: RIGHT },
    },
    {
        name: 'the fresh PIN before a dangerous action',
        ui: () => <Dangerous />,
        before: async (user) => {
            await user.click(screen.getByRole('button', { name: 'Delete' }));
            act(() =>
                lastWrite('post').onSuccess?.({
                    props: { problem: problemOf('step_up_required') },
                }),
            );
        },
        errors: { pin: words },
        sent: { pin: RIGHT },
    },
    {
        name: 'the first code of an app',
        ui: () => (
            <SecuritySettings
                {...security(
                    { totpAvailable: true },
                    {
                        totpEnrolment: {
                            qrDataUri: 'data:image/png;base64,AA==',
                            secretText: 'ABCD EFGH',
                            issuer: 'Dorodi',
                            accountLabel: 'sample',
                        },
                    },
                )}
            />
        ),
        send: w('en', 'auth.totp.confirm'),
        errors: { code: words },
        sent: { code: RIGHT },
    },
    {
        name: 'the withdrawal of an application',
        ui: () => <WithdrawApplication url="/w" />,
        before: press('doctors.withdraw.button'),
        send: w('en', 'doctors.withdraw.confirm'),
        errors: { pin: words },
        sent: { pin: RIGHT },
    },
    {
        name: 'an invitation',
        ui: () => (
            <Invitations
                invitations={[
                    {
                        invitationId: 'i2',
                        kind: 'caregiver',
                        expiresAt: '2026-12-28T04:00:00Z',
                        acceptFrom: null,
                        codeLength: 6,
                        documents: [],
                        turnsOnTwoStep: false,
                        acceptUrl: '/a',
                        declineUrl: '/d',
                    },
                ]}
                stay={null}
                actions={{ back: '/b' }}
            />
        ),
        send: w('en', 'accounts.invitations.accept'),
        errors: { code: words },
        sent: { code: RIGHT },
    },
    {
        name: 'the code of a call',
        ui: () => (
            <CallCode
                terms={{ version: 3, title: 'T', body: 'B', locale: 'en' }}
                postUrl="/j"
            />
        ),
        before: async (user) => user.click(screen.getByRole('checkbox')),
        send: w('en', 'call.join'),
        errors: { code: words },
        sent: { code: RIGHT },
    },
    {
        name: 'a health worker, the code of a patient',
        ui: () => <HelpAPatient {...steps.code!} />,
        send: w('en', 'assist.check_code'),
        errors: { code: words },
        sent: { code: RIGHT },
    },
    {
        name: 'a health worker, the code of a new patient',
        ui: () => <HelpAPatient {...agree} />,
        before: async (user) => user.click(screen.getAllByRole('checkbox')[0]!),
        send: w('en', 'assist.agree_submit'),
        errors: { code: words },
        sent: { code: RIGHT },
    },
    {
        name: 'the phone of an alarm',
        ui: () => (
            <AlarmPhones
                phones={[]}
                most={3}
                waiting={{ name: 'Sample', phone: '*******678' }}
                phonesUrl="/alarm"
            />
        ),
        send: w('en', 'support_office.phones.confirm'),
        errors: { code: words },
        sent: { code: RIGHT },
    },
];

const boxes = () => [
    ...document.querySelectorAll<HTMLInputElement>('input[data-input-otp]'),
];

async function fill(user: UserEvent, digits: string) {
    for (const index of boxes().keys()) {
        await user.click(boxes()[index]!);
        await user.keyboard(digits);
    }
}

/** The server's no to the last write: its words go to the sender and into the page. */
function refuse(
    { problem, errors = {}, kind = 'post' }: Case,
    show: (problem: AuthProblem | null) => void,
) {
    const sent = lastWrite(kind);
    const said = problem ? problemOf(problem) : null;
    const props = { errors, problem: said };

    act(() => {
        playVisit({
            props,
            inBetween: () => {
                setPageProps(props);
                show(said);

                if (said) {
                    sent.onSuccess?.({ props });
                } else {
                    sent.onError?.(errors);
                }
            },
        });
        sent.onFinish?.();
    });
}

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe('a right code after a wrong one', () => {
    it.each(cases.map((one) => [one.name, one] as const))(
        '%s: is sent as it was typed',
        async (_name, one) => {
            const user = userEvent.setup();
            const { rerender } = renderKit(one.ui(null));
            await one.before?.(user);
            const send = async () => {
                if (one.send) {
                    await user.click(
                        screen.getByRole('button', { name: one.send }),
                    );
                }
            };

            await fill(user, WRONG);
            await send();
            refuse(one, (problem) => rerender(one.ui(problem)));

            for (const box of boxes()) {
                expect(box).toHaveValue('');
            }

            expect(boxes()[0]).toHaveFocus();

            await fill(user, RIGHT);
            await send();
            expect(lastWrite(one.kind ?? 'post').data).toMatchObject(one.sent);
        },
        20_000,
    );

    it('the number of a lost phone: is sent as it was typed', async () => {
        const user = userEvent.setup();
        const ui = (props: object) => (
            <LostNumber
                step="number"
                newPhoneMasked={null}
                {...codes}
                problem={null}
                maxUploadMb={10}
                evidenceKinds={[]}
                actions={{
                    sendCode: '/c',
                    verifyCode: '/v',
                    submit: '/l',
                    changeNumber: '/n',
                    signIn: '/i',
                }}
                {...props}
            />
        );
        const { rerender } = renderKit(ui({}));
        await user.type(
            screen.getByRole('textbox', { name: /Your new number/ }),
            '01712345678',
        );
        await user.click(screen.getByRole('button', { name: 'Send code' }));
        const atCode = { step: 'code', newPhoneMasked: phoneMasked };
        rerender(ui(atCode));

        await fill(user, WRONG);
        refuse({ problem: 'code_invalid' } as Case, (problem) =>
            rerender(ui({ ...atCode, problem })),
        );
        expect(boxes()[0]).toHaveValue('');
        await fill(user, RIGHT);
        expect(lastWrite('post').data).toMatchObject({ code: RIGHT });
    });
});

describe('two PINs that are not the same', () => {
    it.each(
        cases
            .filter(({ sent }) => 'pin_confirmation' in sent)
            .map((one) => [one.name, one] as const),
    )(
        '%s: both are emptied, the cursor is in the first, the message is read with it',
        async (_name, one) => {
            const user = userEvent.setup();
            renderKit(one.ui(null));
            await one.before?.(user);
            await fill(user, WRONG);
            const [first, second] = boxes().slice(-2);
            await user.click(second!);
            await user.keyboard('111111');
            await user.click(screen.getByRole('button', { name: one.send }));

            await vi.waitFor(() => expect(second).toHaveValue(''));
            expect(first).toHaveValue('');
            expect(first).toHaveFocus();
            expect(first).toHaveAccessibleDescription(
                /The two PINs do not match/,
            );
            expect(lastWrite(one.kind ?? 'post').data).toBeUndefined();
        },
        20_000,
    );
});
