// Patient forgot PIN (plan-WP-07 decision 12, R1: patient-side accounts only): the phone, the
// 6-digit code, then the new PIN twice. Every other device is signed out when the PIN changes.
import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { Button, buttonVariants } from '@/kit/actions/button';
import {
    AuthFrame,
    CodeSentStatus,
    CodeStep,
    DevMessagesHint,
    PhoneStep,
    PinPairFields,
    ProblemAlert,
    QuietWay,
    checkPinPair,
    useAuthSubmit,
    usePageErrors,
} from '@/kit/auth/code-step';
import type { FieldErrors } from '@/kit/auth/code-step';
import { Alert } from '@/kit/feedback/alert';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { Stepper } from '@/kit/forms/stepper';
import { useI18n } from '@/kit/i18n/i18n';
import type { ForgotPinPageProps } from '@/types/auth-pages';

const stepNumber = { phone: 1, code: 2, new_pin: 3, done: 3 } as const;

export default function ForgotPin(props: ForgotPinPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, submit, submits } = useAuthSubmit();
    const [pin, setPin] = useState('');
    const [confirmation, setConfirmation] = useState('');
    const [clientErrors, setClientErrors] = useState<FieldErrors>({});
    const shown = { ...errors, ...clientErrors };
    const { step, actions } = props;

    return (
        <>
            <Head title={t('auth.forgot.title')} />
            <AuthFrame
                surface="patient_web"
                title={t('auth.forgot.title')}
                description={
                    step === 'phone' ? t('auth.forgot.body') : undefined
                }
            >
                {step === 'done' ? null : (
                    <Stepper
                        label={t('auth.forgot.title')}
                        steps={[
                            t('auth.signup.step_phone'),
                            t('auth.forgot.step_code'),
                            t('auth.forgot.step_pin'),
                        ]}
                        current={stepNumber[step]}
                    />
                )}
                {/* The sign-in sends people here whose PIN an office reset: that is a step, not a mistake of theirs. */}
                {props.problem?.code === 'pin_reset_required' ? (
                    <Alert tone="info" title={t('auth.forgot.sent_here')} />
                ) : (
                    <ProblemAlert
                        problem={props.problem}
                        surface="patient_web"
                    />
                )}
                <ErrorSummary errors={shown} focusKey={submits} />
                <CodeSentStatus
                    phoneMasked={step === 'code' ? props.phoneMasked : null}
                />
                {step === 'phone' ? (
                    <PhoneStep
                        error={errors.phone}
                        busy={busy}
                        onSubmit={(phone) =>
                            submit(actions.sendCode, { phone })
                        }
                    />
                ) : null}
                {step === 'code' ? (
                    <>
                        <CodeStep
                            codeLength={props.codeLength}
                            resendAfterSeconds={props.resendAfterSeconds}
                            manyAsk={props.manyAskForCodes}
                            error={errors.code}
                            busy={busy}
                            onVerify={(code) =>
                                submit(actions.verifyCode, { code })
                            }
                            onResend={() =>
                                submit(actions.sendCode, { resend: true })
                            }
                        />
                        <DevMessagesHint url={props.devMessagesUrl} />
                    </>
                ) : null}
                {step === 'phone' || step === 'code' ? (
                    <QuietWay
                        href={actions.lostNumber}
                        label={t('auth.lost_number')}
                    />
                ) : null}
                {step === 'new_pin' ? (
                    <form
                        noValidate
                        className="flex flex-col gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            const found = checkPinPair(t, pin, confirmation);
                            setClientErrors(found);

                            if (Object.keys(found).length === 0) {
                                submit(actions.setPin, {
                                    pin,
                                    pin_confirmation: confirmation,
                                });
                            }
                        }}
                    >
                        <PinPairFields
                            label={t('auth.pin.new')}
                            pin={pin}
                            confirmation={confirmation}
                            onPinChange={setPin}
                            onConfirmationChange={setConfirmation}
                            errors={shown}
                        />
                        <Alert
                            tone="info"
                            title={t('auth.forgot.devices_note')}
                        />
                        <Button type="submit" block loading={busy}>
                            {t('auth.save_pin')}
                        </Button>
                    </form>
                ) : null}
                {step === 'done' ? (
                    <>
                        <Alert
                            tone="success"
                            announce
                            title={t('auth.forgot.done_title')}
                        >
                            {t('auth.forgot.done_body')}
                        </Alert>
                        <Link
                            href={actions.signIn}
                            className={buttonVariants({ block: true })}
                        >
                            {t('auth.sign_in')}
                        </Link>
                    </>
                ) : null}
            </AuthFrame>
        </>
    );
}
