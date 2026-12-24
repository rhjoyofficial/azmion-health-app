// AD-12, the card "account" (plan-WP-11 decision 50). Owner: the lead. The sign-in number and the PIN of a doctor who lost
// one of them, and the way back from a locked login. The number is always masked; the contact phone is there for the
// call-back before anything is done.
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { phonePairProblem } from '@/kit/admin/staff-invite-form';
import { RestOfErrors } from '@/kit/doctors/form-parts';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { applyDigits } from '@/kit/i18n/format';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, useAdminRun } from '@/kit/layouts/admin-page';
import type { DoctorShowPageProps, StaffWrite } from '@/types/doctors-pages';

type AccountData = NonNullable<DoctorShowPageProps['account']>;

type Step = 'phone' | 'reset' | 'unlock';

/** What is being done, and the version of the moment it was opened: what came later must be seen first. */
type Open = { step: Step; write: StaffWrite; version: string };

type Phone = { value: string | null; text: string };

const emptyPhone: Phone = { value: null, text: '' };

/** The words of each dialog, below `doctors_admin.account`. */
const DIALOG: Record<Step, { title: string; body: string; button: string }> = {
    phone: {
        title: 'phone.change.title',
        body: 'phone.change.body',
        button: 'phone.change',
    },
    reset: { title: 'reset.title', body: 'reset.body', button: 'reset' },
    unlock: { title: 'unlock.title', body: 'unlock.body', button: 'unlock' },
};

/** The fields of the dialog that show their own message. */
const PHONE_FIELDS = ['phone', 'phone_confirmation'] as const;

export default function AccountCard({
    data,
    page,
}: {
    data: AccountData;
    page: DoctorShowPageProps;
}) {
    const { t, digits } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [open, setOpen] = useState<Open | null>(null);
    const [phone, setPhone] = useState<Phone>(emptyPhone);
    const [again, setAgain] = useState<Phone>(emptyPhone);
    const [isBusy, setIsBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const { changePhone, resetSecondStep, recovery, lock } = data;
    const unlock = lock?.unlock ?? null;
    const word = (key: string, values = {}) =>
        t(`doctors_admin.account.${key}`, values);
    const number = (text: string) => applyDigits(text, digits);
    const last = (at: string | null, by: string | null) =>
        at === null
            ? word('never')
            : by === null
              ? format.dateTime(at)
              : word('last', { when: format.dateTime(at), name: by });

    const start = (next: Open) => {
        setErrors({});
        setPhone(emptyPhone);
        setAgain(emptyPhone);
        setOpen(next);
    };
    const close = () => setOpen(null);

    const send = (reason?: string) => {
        if (open === null) {
            return;
        }

        const problem =
            open.step === 'phone' ? phonePairProblem(phone, again) : null;

        if (problem !== null) {
            setErrors({
                [phone.value === null ? 'phone' : 'phone_confirmation']:
                    t(problem),
            });

            return;
        }

        const { version } = open;
        setIsBusy(true);
        setErrors({});
        run(
            {
                method: 'post',
                url: open.write.url,
                data:
                    open.step === 'phone'
                        ? {
                              phone: phone.value,
                              phone_confirmation: again.value,
                              reason,
                              version,
                          }
                        : { reason, version },
            },
            {
                onSuccess: close,
                // The question for the PIN takes the place of this dialog; a refusal after it stands on the card.
                onDeferred: close,
                onError: setErrors,
                onFinish: () => setIsBusy(false),
            },
        );
    };

    return (
        <AdminCard title={word('title')}>
            {open === null ? <RestOfErrors errors={errors} /> : null}
            {lock === null ? null : (
                <Alert tone="danger" title={word('locked')}>
                    <p>
                        {lock.since === null
                            ? word('locked.no_time')
                            : word('locked.since', {
                                  when: format.dateTime(lock.since),
                              })}
                    </p>
                    <p>{word('locked.hint')}</p>
                </Alert>
            )}
            <dl className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Fact label={word('phone')}>
                    <span dir="ltr">{number(data.signInPhoneMasked)}</span>
                </Fact>
                {changePhone === null ? null : (
                    <Fact label={word('contact')}>
                        {data.contactPhone === null ? (
                            word('contact.none')
                        ) : (
                            <span dir="ltr">{number(data.contactPhone)}</span>
                        )}
                    </Fact>
                )}
                <Fact label={word('phone.last')}>
                    {last(recovery.phoneChangedAt, recovery.phoneChangedBy)}
                </Fact>
                <Fact label={word('reset.last')}>
                    {last(
                        recovery.secondStepResetAt,
                        recovery.secondStepResetBy,
                    )}
                </Fact>
            </dl>
            <p className="text-small text-text-secondary">{word('rule')}</p>
            <div className="flex flex-wrap gap-3">
                {changePhone === null ? null : (
                    <Button
                        variant="secondary"
                        onClick={() =>
                            start({
                                step: 'phone',
                                write: changePhone,
                                version: data.phoneVersion,
                            })
                        }
                    >
                        {word('phone.change')}
                    </Button>
                )}
                {resetSecondStep === null ? null : (
                    <Button
                        variant="secondary"
                        onClick={() =>
                            start({
                                step: 'reset',
                                write: resetSecondStep,
                                version: data.secondStepVersion,
                            })
                        }
                    >
                        {word('reset')}
                    </Button>
                )}
                {lock === null || unlock === null ? null : (
                    <Button
                        variant="secondary"
                        onClick={() =>
                            start({
                                step: 'unlock',
                                write: unlock,
                                version: lock.version,
                            })
                        }
                    >
                        {word('unlock')}
                    </Button>
                )}
            </div>
            {open === null ? null : (
                <ConfirmDialog
                    open
                    onOpenChange={(next) => (next ? undefined : close())}
                    title={word(DIALOG[open.step].title, {
                        name: page.doctor.name,
                    })}
                    description={word(DIALOG[open.step].body)}
                    confirmLabel={word(DIALOG[open.step].button)}
                    tone={open.step === 'reset' ? 'danger' : 'confirm'}
                    reasonRequired={{ minLength: 1, maxLength: 500 }}
                    busy={isBusy}
                    onConfirm={send}
                >
                    {open.step === 'phone' ? (
                        <>
                            <NumberField
                                label={word('phone.new')}
                                error={errors.phone}
                                disabled={isBusy}
                                value={phone}
                                onChange={setPhone}
                            />
                            <NumberField
                                label={word('phone.new_again')}
                                error={errors.phone_confirmation}
                                disabled={isBusy}
                                value={again}
                                onChange={setAgain}
                            />
                        </>
                    ) : null}
                    <RestOfErrors
                        errors={errors}
                        shown={open.step === 'phone' ? PHONE_FIELDS : []}
                    />
                </ConfirmDialog>
            )}
            {dialog}
        </AdminCard>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-1">
            <dt className="text-small text-text-secondary">{label}</dt>
            <dd className="text-body text-text-primary">{children}</dd>
        </div>
    );
}

function NumberField({
    label,
    error,
    disabled,
    value,
    onChange,
}: {
    label: string;
    error?: string;
    disabled: boolean;
    value: Phone;
    onChange: (phone: Phone) => void;
}) {
    return (
        <FormField
            label={label}
            error={error}
            required
            disabled={disabled}
            className="w-full max-w-72"
        >
            {(control) => (
                <PhoneInput
                    {...control}
                    autoComplete="off"
                    value={value.value}
                    onValueChange={(result) =>
                        onChange({ value: result.value, text: result.text })
                    }
                />
            )}
        </FormField>
    );
}
