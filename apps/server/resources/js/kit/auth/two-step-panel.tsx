// The security page of every surface (WB-27 security tab, DC-30, the staff security page;
// plan-WP-07 decisions 13 to 18, 21, 25, 38, CR-05, R4, R6):
// - TwoStepPanel: two-step on or off. Only accounts whose every role is on the admin list get a
//   switch; everyone else reads "Required by your role" and never sees an off switch (CR-05).
//   Off asks the current second step (and a step-up); on asks a fresh phone code and the PIN
//   (FL-04). Staff and doctors can add an authenticator app and make new recovery codes.
// - PinChangeSection, PhoneChangeSection, and SecuritySettings, which puts them together with the
//   device list and the step-up dialog. The three security pages differ only by layout.
import type { Errors } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { Banner } from '@/kit/feedback/banner';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FormField } from '@/kit/forms/form-field';
import { OtpInput } from '@/kit/forms/otp-input';
import { PhoneInput } from '@/kit/forms/phone-input';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { Switch } from '@/kit/forms/switch';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type {
    AuthSurface,
    PhoneChangeProps,
    SecondStepMethod,
    SecurityPageProps,
    TwoStepStatus,
} from '@/types/auth-pages';
import {
    CODE_LENGTH,
    PIN_LENGTH,
    PinPairFields,
    ProblemAlert,
    SecondStepField,
    checkPinPair,
    firstError,
} from './code-step';
import type { FieldErrors } from './code-step';
import { DeviceList } from './device-list';
import { RecoveryCodes, TotpEnrolmentPanel } from './recovery-codes';
import { useStepUp } from './step-up-dialog';
import type { RunAction } from './step-up-dialog';

/** A white card with a heading (h2) on the security page. */
function Card({
    title,
    children,
    className,
}: {
    title?: string;
    children: ReactNode;
    className?: string;
}) {
    const headingId = useId();

    return (
        <section
            aria-labelledby={title ? headingId : undefined}
            className={cn(
                'flex flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4',
                className,
            )}
        >
            {title ? (
                <h2 id={headingId} className="text-h2 text-text-primary">
                    {title}
                </h2>
            ) : null}
            {children}
        </section>
    );
}

/** The second step typed into a dialog: 6 digits of the enrolled method (R6). */
function secondStepData(method: SecondStepMethod, value: string) {
    return method === 'pin' ? { pin: value } : { code: value };
}

export function TwoStepPanel({
    twoStep,
    phoneMasked,
    actions,
    totpEnrolment,
    run,
}: {
    twoStep: TwoStepStatus;
    phoneMasked: string;
    actions: SecurityPageProps['actions'];
    totpEnrolment: SecurityPageProps['totpEnrolment'];
    run: RunAction;
}) {
    const { t } = useI18n();
    const headingId = useId();
    const [dialog, setDialog] = useState<'off' | 'on' | 'codes' | 'pin' | null>(
        null,
    );
    const [value, setValue] = useState('');
    const [code, setCode] = useState('');
    const [errors, setErrors] = useState<FieldErrors>({});
    const [busy, setBusy] = useState(false);
    const method = twoStep.method;

    const open = (which: 'off' | 'on' | 'codes' | 'pin') => {
        setValue('');
        setCode('');
        setErrors({});
        setDialog(which);

        if (which === 'on' && actions.enableTwoStepCode) {
            // FL-04 step 4: a fresh phone code first.
            router.post(
                actions.enableTwoStepCode,
                {},
                { preserveScroll: true, preserveState: true },
            );
        }
    };

    const close = () => {
        setDialog(null);
        setBusy(false);
    };

    // A dialog closes when the server took the action, or when the step-up dialog takes over.
    const closing = {
        onSuccess: close,
        onDeferred: close,
        onFinish: () => setBusy(false),
    };
    const formatError =
        method === 'pin' ? t('auth_errors.pin_format') : t('auth.code_format');

    const turnOff = () => {
        const url = actions.disableTwoStep;

        if (!url) {
            return;
        }

        if (value.length !== PIN_LENGTH) {
            setErrors({ second: formatError });

            return;
        }

        setBusy(true);
        run(
            {
                method: 'post',
                url,
                data: secondStepData(method, value),
            },
            {
                ...closing,
                onError: (found: Errors) =>
                    setErrors({ second: firstError(found, ['pin', 'code']) }),
            },
        );
    };

    const turnOn = () => {
        const url = actions.enableTwoStep;

        if (!url) {
            return;
        }

        const found: FieldErrors = {};

        if (code.length !== CODE_LENGTH) {
            found.code = t('auth.code_format');
        }

        if (value.length !== PIN_LENGTH) {
            found.second = formatError;
        }

        setErrors(found);

        if (Object.keys(found).length > 0) {
            return;
        }

        setBusy(true);
        run(
            {
                method: 'post',
                url,
                // R6: a TOTP user confirms with the authenticator code, never the PIN.
                data:
                    method === 'pin'
                        ? { code, pin: value }
                        : { code, totp_code: value },
            },
            {
                ...closing,
                onError: (errors2: Errors) =>
                    setErrors({
                        code: firstError(errors2, ['code']),
                        second: firstError(errors2, ['pin', 'totp_code']),
                    }),
            },
        );
    };

    // Decision 13: back from the authenticator to the PIN, with the current authenticator code (and step-up).
    const switchToPin = () => {
        if (!actions.switchToPin) {
            return;
        }

        if (value.length !== CODE_LENGTH) {
            setErrors({ second: t('auth.code_format') });

            return;
        }

        setBusy(true);
        run(
            {
                method: 'post',
                url: actions.switchToPin,
                data: { method: 'pin', code: value },
            },
            {
                ...closing,
                onError: (found: Errors) =>
                    setErrors({ second: firstError(found, ['code']) }),
            },
        );
    };

    return (
        <section aria-labelledby={headingId} className="flex flex-col gap-4">
            <h2 id={headingId} className="text-h2 text-text-primary">
                {t('auth.two_step')}
            </h2>
            <p className="text-body text-text-secondary">
                {t('auth.two_step.intro')}
            </p>
            <p className="text-body text-text-primary">
                {twoStep.enabled
                    ? t('auth.two_step.is_on')
                    : t('auth.two_step.is_off')}{' '}
                {method === 'pin'
                    ? t('auth.two_step.method_pin')
                    : t('auth.two_step.method_totp')}
            </p>
            {twoStep.mayDisable ? (
                <Switch
                    label={t('auth.two_step')}
                    hint={t('auth.two_step.switch_hint')}
                    checked={twoStep.enabled}
                    onCheckedChange={(on) => open(on ? 'on' : 'off')}
                />
            ) : (
                <div className="flex flex-col items-start gap-2">
                    <Badge tone="primary" icon={ShieldCheck}>
                        {t('auth.required_by_role')}
                    </Badge>
                    <p className="text-caption-regular text-text-secondary">
                        {t('auth.two_step.required_body')}
                    </p>
                </div>
            )}
            {twoStep.totpRecommended && method === 'pin' ? (
                <Banner
                    kind="info"
                    title={t('auth.totp_recommended.title')}
                    message={t('auth.totp_recommended.body')}
                />
            ) : null}
            {twoStep.totpAvailable && method === 'pin' ? (
                totpEnrolment && actions.totpConfirm ? (
                    <TotpEnrolmentPanel
                        totp={totpEnrolment}
                        busy={busy}
                        error={errors.totp}
                        onConfirm={(typed) => {
                            if (!actions.totpConfirm) {
                                return;
                            }

                            setBusy(true);
                            run(
                                {
                                    method: 'post',
                                    url: actions.totpConfirm,
                                    data: { code: typed },
                                },
                                {
                                    onFinish: () => setBusy(false),
                                    onError: (found: Errors) =>
                                        setErrors({
                                            totp: firstError(found, ['code']),
                                        }),
                                },
                            );
                        }}
                    />
                ) : actions.totpStart ? (
                    <div className="flex flex-col items-start gap-2">
                        <p className="text-body text-text-secondary">
                            {t('auth.totp.offer')}
                        </p>
                        <Button
                            variant="secondary"
                            onClick={() => {
                                if (actions.totpStart) {
                                    run({
                                        method: 'post',
                                        url: actions.totpStart,
                                    });
                                }
                            }}
                        >
                            {t('auth.totp.start')}
                        </Button>
                    </div>
                ) : null
            ) : null}
            {method === 'totp' &&
            twoStep.recoveryCodesLeft !== null &&
            actions.recoveryCodes ? (
                <div className="flex flex-col items-start gap-2">
                    <p className="text-body text-text-primary">
                        {t('auth.recovery.left', {
                            count: twoStep.recoveryCodesLeft,
                        })}
                    </p>
                    <Button variant="secondary" onClick={() => open('codes')}>
                        {t('auth.recovery.regenerate')}
                    </Button>
                </div>
            ) : null}
            {method === 'totp' && actions.switchToPin ? (
                <div className="flex flex-col items-start gap-2">
                    <Button variant="secondary" onClick={() => open('pin')}>
                        {t('auth.totp.switch_to_pin')}
                    </Button>
                </div>
            ) : null}
            <ConfirmDialog
                open={dialog === 'pin'}
                onOpenChange={(next) => (next ? null : close())}
                title={t('auth.totp.switch_to_pin_title')}
                description={t('auth.totp.switch_to_pin_body')}
                confirmLabel={t('auth.totp.switch_to_pin')}
                busy={busy}
                onConfirm={switchToPin}
            >
                <SecondStepField
                    id="switch-to-pin-field"
                    method="totp"
                    value={value}
                    onChange={setValue}
                    error={errors.second}
                />
            </ConfirmDialog>
            <ConfirmDialog
                open={dialog === 'off'}
                onOpenChange={(next) => (next ? null : close())}
                tone="danger"
                title={t('auth.two_step.off_title')}
                description={t('auth.two_step.off_body')}
                confirmLabel={t('auth.two_step.off_confirm')}
                busy={busy}
                onConfirm={turnOff}
            >
                <SecondStepField
                    id="two-step-off-field"
                    method={method}
                    value={value}
                    onChange={setValue}
                    error={errors.second}
                />
            </ConfirmDialog>
            <ConfirmDialog
                open={dialog === 'on'}
                onOpenChange={(next) => (next ? null : close())}
                title={t('auth.two_step.on_title')}
                description={
                    <span role="status">
                        {t('auth.code_sent')}:{' '}
                        <span dir="ltr">{phoneMasked}</span>
                    </span>
                }
                confirmLabel={t('auth.two_step.on_confirm')}
                busy={busy}
                onConfirm={turnOn}
            >
                <div className="flex flex-col gap-4">
                    <FormField
                        id="two-step-on-code"
                        label={t('auth.enter_code')}
                        error={errors.code}
                        required
                    >
                        {(control) => (
                            <OtpInput
                                {...control}
                                length={CODE_LENGTH}
                                value={code}
                                onChange={setCode}
                            />
                        )}
                    </FormField>
                    <SecondStepField
                        id="two-step-on-second"
                        method={method}
                        value={value}
                        onChange={setValue}
                        error={errors.second}
                    />
                </div>
            </ConfirmDialog>
            <ConfirmDialog
                open={dialog === 'codes'}
                onOpenChange={(next) => (next ? null : close())}
                title={t('auth.recovery.regenerate_title')}
                description={t('auth.recovery.regenerate_body')}
                confirmLabel={t('auth.recovery.regenerate')}
                busy={busy}
                onConfirm={() => {
                    if (actions.recoveryCodes) {
                        setBusy(true);
                        run(
                            { method: 'post', url: actions.recoveryCodes },
                            closing,
                        );
                    }
                }}
            />
        </section>
    );
}

/** Change PIN: the current PIN, then the new one twice (PUT to `actions.changePin`). */
export function PinChangeSection({
    url,
    run,
}: {
    url: string;
    run: RunAction;
}) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    const [current, setCurrent] = useState('');
    const [pin, setPin] = useState('');
    const [confirmation, setConfirmation] = useState('');
    const [errors, setErrors] = useState<FieldErrors>({});
    const [submits, setSubmits] = useState(0);
    const [busy, setBusy] = useState(false);
    const formId = useId();

    const reset = () => {
        setCurrent('');
        setPin('');
        setConfirmation('');
        setErrors({});
    };

    return (
        <Card title={t('auth.pin.title')}>
            <p className="text-body text-text-secondary">
                {t('auth.pin.intro')}
            </p>
            {open ? (
                <form
                    id={formId}
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        setSubmits((count) => count + 1);
                        const found: FieldErrors =
                            current.length !== PIN_LENGTH
                                ? { current_pin: t('auth_errors.pin_format') }
                                : checkPinPair(t, pin, confirmation);
                        setErrors(found);

                        if (Object.keys(found).length > 0) {
                            return;
                        }

                        setBusy(true);
                        run(
                            {
                                method: 'put',
                                url,
                                data: {
                                    current_pin: current,
                                    pin,
                                    pin_confirmation: confirmation,
                                },
                            },
                            {
                                onSuccess: () => {
                                    reset();
                                    setOpen(false);
                                },
                                onError: (found2: Errors) =>
                                    setErrors({
                                        current_pin: firstError(found2, [
                                            'current_pin',
                                        ]),
                                        pin: firstError(found2, ['pin']),
                                        pin_confirmation: firstError(found2, [
                                            'pin_confirmation',
                                        ]),
                                    }),
                                onFinish: () => setBusy(false),
                            },
                        );
                    }}
                >
                    <ErrorSummary errors={errors} focusKey={submits} />
                    <SecondStepField
                        id="current_pin"
                        method="pin"
                        value={current}
                        onChange={setCurrent}
                        error={errors.current_pin}
                    />
                    <PinPairFields
                        label={t('auth.pin.new')}
                        pin={pin}
                        confirmation={confirmation}
                        onPinChange={setPin}
                        onConfirmationChange={setConfirmation}
                        errors={errors}
                    />
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" loading={busy}>
                            {t('auth.save_pin')}
                        </Button>
                        <Button
                            variant="secondary"
                            disabled={busy}
                            onClick={() => {
                                reset();
                                setOpen(false);
                            }}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                    </div>
                </form>
            ) : (
                <Button
                    variant="secondary"
                    className="self-start"
                    onClick={() => setOpen(true)}
                >
                    {t('auth.pin.change')}
                </Button>
            )}
        </Card>
    );
}

/**
 * Change phone number (decision 38): the new number (step-up first), then the codes sent to the
 * old AND the new number on one form (PhoneChangeProps, while a change is open).
 */
export function PhoneChangeSection({
    surface,
    phoneMasked,
    startUrl,
    phoneChange,
    run,
}: {
    surface: AuthSurface;
    phoneMasked: string;
    startUrl: string;
    phoneChange: PhoneChangeProps | null;
    run: RunAction;
}) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    const [phone, setPhone] = useState<FieldResult<string>>({
        value: null,
        text: '',
    });
    const [oldCode, setOldCode] = useState('');
    const [newCode, setNewCode] = useState('');
    const [errors, setErrors] = useState<FieldErrors>({});
    const [busy, setBusy] = useState(false);

    return (
        <Card title={t('auth.change_phone')}>
            <p className="text-body text-text-secondary">
                {t('auth.phone.current')}{' '}
                <span dir="ltr" className="text-body-strong text-text-primary">
                    {phoneMasked}
                </span>
            </p>
            {phoneChange ? (
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const found: FieldErrors = {};

                        if (oldCode.length !== phoneChange.codeLength) {
                            found.old_code = t('auth.code_format');
                        }

                        if (newCode.length !== phoneChange.codeLength) {
                            found.new_code = t('auth.code_format');
                        }

                        setErrors(found);

                        if (Object.keys(found).length > 0) {
                            return;
                        }

                        setBusy(true);
                        run(
                            {
                                method: 'post',
                                url: phoneChange.actions.confirm,
                                data: { old_code: oldCode, new_code: newCode },
                            },
                            {
                                onError: (found2: Errors) =>
                                    setErrors({
                                        old_code: firstError(found2, [
                                            'old_code',
                                        ]),
                                        new_code: firstError(found2, [
                                            'new_code',
                                        ]),
                                    }),
                                onFinish: () => setBusy(false),
                            },
                        );
                    }}
                >
                    <p role="status" className="text-body text-text-secondary">
                        {t('auth.phone.codes_sent')}
                    </p>
                    <ProblemAlert
                        problem={phoneChange.problem}
                        surface={surface}
                    />
                    <FormField
                        id="old_code"
                        label={t('auth.phone.old_code', {
                            phone: phoneChange.oldPhoneMasked,
                        })}
                        error={errors.old_code}
                        required
                    >
                        {(control) => (
                            <OtpInput
                                {...control}
                                length={phoneChange.codeLength}
                                value={oldCode}
                                onChange={setOldCode}
                            />
                        )}
                    </FormField>
                    <FormField
                        id="new_code"
                        label={t('auth.phone.new_code', {
                            phone: phoneChange.newPhoneMasked,
                        })}
                        error={errors.new_code}
                        required
                    >
                        {(control) => (
                            <OtpInput
                                {...control}
                                length={phoneChange.codeLength}
                                value={newCode}
                                onChange={setNewCode}
                            />
                        )}
                    </FormField>
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" loading={busy}>
                            {t('auth.phone.confirm')}
                        </Button>
                        <Button
                            variant="secondary"
                            disabled={busy}
                            onClick={() =>
                                run({
                                    method: 'post',
                                    url: phoneChange.actions.cancel,
                                })
                            }
                        >
                            {t('common.actions.cancel')}
                        </Button>
                    </div>
                </form>
            ) : open ? (
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (phone.value === null) {
                            setErrors({
                                phone:
                                    phone.error ??
                                    t('auth_errors.phone_invalid'),
                            });

                            return;
                        }

                        setErrors({});
                        setBusy(true);
                        run(
                            {
                                method: 'post',
                                url: startUrl,
                                data: { phone: phone.value },
                            },
                            {
                                onError: (found: Errors) =>
                                    setErrors({
                                        phone: firstError(found, ['phone']),
                                    }),
                                onFinish: () => setBusy(false),
                            },
                        );
                    }}
                >
                    <FormField
                        id="new_phone"
                        label={t('auth.phone.new')}
                        hint={t('auth.phone.new_hint')}
                        error={errors.phone}
                        required
                    >
                        {(control) => (
                            <PhoneInput {...control} onValueChange={setPhone} />
                        )}
                    </FormField>
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" loading={busy}>
                            {t('auth.send_code')}
                        </Button>
                        <Button
                            variant="secondary"
                            disabled={busy}
                            onClick={() => {
                                setErrors({});
                                setOpen(false);
                            }}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                    </div>
                </form>
            ) : (
                <Button
                    variant="secondary"
                    className="self-start"
                    onClick={() => setOpen(true)}
                >
                    {t('auth.change_phone')}
                </Button>
            )}
        </Card>
    );
}

/** The phone move confirm step rides on the security page while a change is open. */
export type SecuritySettingsProps = SecurityPageProps & {
    phoneChange?: PhoneChangeProps | null;
};

/** The whole security page body; every request goes through the step-up aware sender. */
export function SecuritySettings(props: SecuritySettingsProps) {
    const { t } = useI18n();
    const stepUp = useStepUp({
        stepUpUrl: props.actions.stepUp,
        method: props.twoStep.method,
        stepUpMinutes: props.stepUpMinutes,
    });
    const problem =
        props.problem?.code === 'step_up_required' ? null : props.problem;

    return (
        <div className="mx-auto flex w-full max-w-3xl flex-col gap-6">
            <p className="text-body text-text-secondary">
                {t('auth.security.intro')}
            </p>
            <ProblemAlert problem={problem} surface={props.surface} />
            {props.recoveryCodes && props.recoveryCodes.length > 0 ? (
                <RecoveryCodes codes={props.recoveryCodes} />
            ) : null}
            {props.actions.disableTwoStep === null ? null : (
                <Card>
                    <TwoStepPanel
                        twoStep={props.twoStep}
                        phoneMasked={props.phoneMasked}
                        actions={props.actions}
                        totpEnrolment={props.totpEnrolment}
                        run={stepUp.run}
                    />
                </Card>
            )}
            <PinChangeSection url={props.actions.changePin} run={stepUp.run} />
            {props.actions.startPhoneChange === null ? null : (
                <PhoneChangeSection
                    phoneMasked={props.phoneMasked}
                    surface={props.surface}
                    startUrl={props.actions.startPhoneChange}
                    phoneChange={props.phoneChange ?? null}
                    run={stepUp.run}
                />
            )}
            <Card>
                <DeviceList
                    devices={props.devices}
                    revokeUrls={props.actions.revokeDevice}
                    signOutOthersUrl={props.actions.signOutOthers}
                    run={stepUp.run}
                />
            </Card>
            {stepUp.dialog}
        </div>
    );
}
