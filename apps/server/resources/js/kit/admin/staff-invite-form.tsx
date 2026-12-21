// The AD-08 invite form (plan-WP-09 decision 36), a side sheet opened from the staff list (the
// props contract has no invite page, group F departure F-2). The phone number is the only proof
// of identity at first enrolment, so it is typed twice (a mismatch is stopped here, the server
// checks again) and shown in full before the invite goes out. Roles that need an enrolled second
// step (ADM and roles that manage roles) are never offered at invite: they are given later on the
// detail page. The invite grants roles, so it may ask for a step-up (useAdminRun).
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Sheet } from '@/kit/feedback/sheet';
import { Checkbox } from '@/kit/forms/checkbox';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { useAdminRun } from '@/kit/layouts/admin-page';
import type { StaffRoleOption } from '@/types/admin-pages';

type Phone = { value: string | null; text: string };

const emptyPhone: Phone = { value: null, text: '' };

/** The browser-side check of a number typed twice: an error key, or null. */
export function phonePairProblem(first: Phone, second: Phone): string | null {
    if (first.value === null) {
        return 'admin_staff.error.phone_invalid';
    }

    return first.value === second.value
        ? null
        : 'admin_staff.error.phone_mismatch';
}

export function StaffInviteForm({
    open,
    onOpenChange,
    url,
    roleOptions,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    url: string;
    roleOptions: StaffRoleOption[];
}) {
    const { t, locale } = useI18n();
    const { run, dialog } = useAdminRun();
    const [phone, setPhone] = useState<Phone>(emptyPhone);
    const [phoneAgain, setPhoneAgain] = useState<Phone>(emptyPhone);
    const [displayName, setDisplayName] = useState('');
    const [title, setTitle] = useState('');
    const [email, setEmail] = useState('');
    const [roles, setRoles] = useState<string[]>([]);
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [confirming, setConfirming] = useState(false);
    const [busy, setBusy] = useState(false);
    const offered = roleOptions.filter((role) => !role.needsEnrolment);

    const reset = () => {
        setPhone(emptyPhone);
        setPhoneAgain(emptyPhone);
        setDisplayName('');
        setTitle('');
        setEmail('');
        setRoles([]);
        setReason('');
        setErrors({});
    };

    const check = () => {
        const next: Record<string, string> = {};
        const pair = phonePairProblem(phone, phoneAgain);

        if (pair === 'admin_staff.error.phone_invalid') {
            next.phone = t(pair);
        } else if (pair) {
            next.phoneAgain = t(pair);
        }

        if (displayName.trim() === '') {
            next.displayName = t('admin_staff.error.name_required');
        }

        if (roles.length === 0) {
            next.roles = t('admin_staff.error.roles_required');
        }

        setErrors(next);

        if (Object.keys(next).length === 0) {
            setConfirming(true);
        }
    };

    const send = () => {
        setBusy(true);
        run(
            {
                method: 'post',
                url,
                data: {
                    phone: phone.value,
                    phoneAgain: phoneAgain.value,
                    displayName: displayName.trim(),
                    title: title.trim(),
                    email: email.trim(),
                    roles,
                    reason: reason.trim(),
                },
            },
            {
                onSuccess: () => {
                    setConfirming(false);
                    reset();
                    onOpenChange(false);
                },
                onDeferred: () => setConfirming(false),
                onError: (next) => {
                    setConfirming(false);
                    setErrors(
                        Object.fromEntries(
                            Object.entries(next).map(([key, value]) => [
                                key,
                                String(value),
                            ]),
                        ),
                    );
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <>
            <Sheet
                open={open}
                onOpenChange={onOpenChange}
                title={t('admin_staff.invite')}
                description={t('admin_staff.invite.description')}
                footer={
                    <Button onClick={check}>
                        {t('admin_staff.invite.continue')}
                    </Button>
                }
            >
                <form
                    noValidate
                    className="flex flex-col gap-4 px-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        check();
                    }}
                >
                    <FormField
                        label={t('admin_staff.field.phone')}
                        error={errors.phone}
                    >
                        {(control) => (
                            <PhoneInput
                                {...control}
                                value={phone.value}
                                onValueChange={(result) =>
                                    setPhone({
                                        value: result.value,
                                        text: result.text,
                                    })
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_staff.field.phone_again')}
                        error={errors.phoneAgain}
                    >
                        {(control) => (
                            <PhoneInput
                                {...control}
                                value={phoneAgain.value}
                                onValueChange={(result) =>
                                    setPhoneAgain({
                                        value: result.value,
                                        text: result.text,
                                    })
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_staff.field.name')}
                        error={errors.displayName}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={80}
                                value={displayName}
                                onChange={(event) =>
                                    setDisplayName(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_staff.field.title')}
                        error={errors.title}
                        optional
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={80}
                                value={title}
                                onChange={(event) =>
                                    setTitle(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_staff.field.email')}
                        error={errors.email}
                        optional
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                type="email"
                                value={email}
                                onChange={(event) =>
                                    setEmail(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <fieldset className="flex flex-col gap-2">
                        <legend className="text-label text-text-primary">
                            {t('admin_staff.field.roles')}
                        </legend>
                        <p className="text-caption-regular text-text-secondary">
                            {t('admin_staff.invite.roles_hint')}
                        </p>
                        {offered.map((role) => (
                            <Checkbox
                                key={role.code}
                                label={
                                    locale === 'bn' ? role.nameBn : role.nameEn
                                }
                                checked={roles.includes(role.code)}
                                onCheckedChange={(next) =>
                                    setRoles((current) =>
                                        next === true
                                            ? [...current, role.code]
                                            : current.filter(
                                                  (code) => code !== role.code,
                                              ),
                                    )
                                }
                            />
                        ))}
                        <FieldError id="invite-roles-error">
                            {errors.roles}
                        </FieldError>
                    </fieldset>
                    <FormField
                        label={t('admin_common.reason.label')}
                        hint={t('admin_common.reason.hint')}
                        error={errors.reason}
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                maxLength={500}
                                value={reason}
                                onChange={(event) =>
                                    setReason(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <p className="text-small text-text-secondary">
                        {t('admin_common.step_up.note')}
                    </p>
                </form>
            </Sheet>
            <ConfirmDialog
                open={confirming}
                onOpenChange={setConfirming}
                title={t('admin_staff.invite.confirm.title')}
                description={
                    <>
                        <span className="block text-body-strong text-text-primary">
                            {t('admin_staff.invite.confirm.phone', {
                                phone: phone.value ?? '',
                            })}
                        </span>
                        <span className="block">
                            {t('admin_staff.invite.confirm.check')}
                        </span>
                    </>
                }
                confirmLabel={t('admin_staff.invite.confirm.submit')}
                busy={busy}
                onConfirm={send}
            />
            {dialog}
        </>
    );
}
