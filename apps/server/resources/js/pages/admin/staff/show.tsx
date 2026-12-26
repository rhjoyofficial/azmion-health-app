// AD-08 staff detail (plan-WP-09 decisions 35 to 38, 54; not drawn in Figma: built from the kit
// patterns of AD-07 and AD-08). ADM only. Cards: name and title (row version), the BMDC number
// (its own step-up write, never on one's own profile), roles (Give role / Remove role, one
// change at a time, with the roles set version; ADM and role-managing roles only once the
// second step is set; a partner account gets a line why its roles are not given here, R2-L1),
// the phone number (typed twice, shown in full, a lost-SIM change resets the
// second step), and the account (lock, unlock, reset the second step, a new sign-in window).
// When the target holds or ever held ADM the reset and the phone change only send a request: another admin
// approves it from their own session (the card "Waiting for a second admin", WP-09 security
// review FIX-1). Every write asks for a reason; the server checks every rule again and refuses
// one's own account. The name and title form and the BMDC form are each one snapshot with the
// profile version they were filled from (kit/data/versioned-form): every write here keeps the page,
// so a newer profile may arrive under them.
import { Link } from '@inertiajs/react';
import { History, KeyRound, Lock, LockOpen, Phone, Save } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { router } from '@inertiajs/react';
import type { Page } from '@inertiajs/core';
import { Button } from '@/kit/actions/button';
import { keepUnlessStale, unlessExpired } from '@/kit/data/stale-write';
import { ChangedElsewhere, useVersionedForm } from '@/kit/data/versioned-form';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Sheet } from '@/kit/feedback/sheet';
import { FormField } from '@/kit/forms/form-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { phonePairProblem } from '@/kit/admin/staff-invite-form';
import { StaffApprovalList } from '@/kit/admin/staff-approvals';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { StaffRoleOption, StaffShowPageProps } from '@/types/admin-pages';

type Phone = { value: string | null; text: string };

type Pending =
    | { kind: 'profile' }
    | { kind: 'bmdc' }
    | { kind: 'give' | 'remove'; role: StaffRoleOption }
    | { kind: 'phone' }
    | { kind: 'lock' | 'unlock' | 'reset' | 'reopen' };

const emptyPhone: Phone = { value: null, text: '' };

type Profile = StaffShowPageProps['profile'];
type Names = { displayName: string; title: string };

const namesOf = (profile: Profile) => ({
    version: profile.version,
    values: {
        displayName: profile.displayName,
        title: profile.title ?? '',
    },
});
const sameNames = (a: Names, b: Names) =>
    a.displayName.trim() === b.displayName.trim() &&
    a.title.trim() === b.title.trim();

const bmdcOf = (profile: Profile) => ({
    version: profile.version,
    values: profile.bmdcNumber ?? '',
});
const sameBmdc = (a: string, b: string) => a.trim() === b.trim();

/** The profile of the page a write came back with. */
const profileOf = (page: Page): Profile =>
    (page.props as unknown as StaffShowPageProps).profile;

export default function StaffShow({
    profile,
    roles,
    roleOptions,
    secondStep,
    isSelf,
    needsApprover,
    approvals,
    actions,
}: StaffShowPageProps) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const names = useVersionedForm(namesOf(profile), sameNames);
    const { displayName, title } = names.typed;
    const bmdcForm = useVersionedForm(bmdcOf(profile), sameBmdc);
    const bmdc = bmdcForm.typed;
    const [phoneOpen, setPhoneOpen] = useState(false);
    const [phone, setPhone] = useState<Phone>(emptyPhone);
    const [phoneAgain, setPhoneAgain] = useState<Phone>(emptyPhone);
    const [phoneError, setPhoneError] = useState<{
        field: 'phone' | 'phoneAgain';
        message: string;
    } | null>(null);
    const [pending, setPending] = useState<Pending | null>(null);
    const [busy, setBusy] = useState(false);
    const roleName = (role: StaffRoleOption) =>
        locale === 'bn' ? role.nameBn : role.nameEn;
    const name = profile.displayName;

    const close = () => {
        setPending(null);
    };
    const callbacks = {
        onSuccess: close,
        onDeferred: close,
        onError: unlessExpired(close),
        onFinish: () => setBusy(false),
    };

    const waitsForSecondAdmin =
        needsApprover &&
        pending !== null &&
        (pending.kind === 'reset' || pending.kind === 'phone');
    // The owner's decision B: giving a role with admin power waits for another admin when one exists.
    const grantWaits =
        pending?.kind === 'give' && pending.role.waitsForSecondAdmin === true;
    const openGrant = approvals.find(
        (row) => row.action === 'staff_roles_admin_grant',
    );

    const confirm = (reason?: string) => {
        if (!pending) {
            return;
        }

        setBusy(true);

        switch (pending.kind) {
            case 'profile':
                router.visit(actions.updateProfile, {
                    method: 'patch',
                    data: {
                        displayName: displayName.trim(),
                        title: title.trim(),
                        // The version these values were typed on, never a newer one.
                        version: names.version,
                        reason,
                    },
                    preserveScroll: true,
                    preserveState: keepUnlessStale,
                    ...callbacks,
                    onSuccess: (page) => {
                        close();
                        names.saved(namesOf(profileOf(page)), names.typed);
                    },
                });

                return;
            case 'bmdc':
                run(
                    {
                        method: 'put',
                        url: actions.setBmdc ?? '',
                        data: {
                            bmdcNumber: bmdc.trim(),
                            version: bmdcForm.version,
                            reason,
                        },
                    },
                    {
                        ...callbacks,
                        onSuccess: (page) => {
                            close();
                            bmdcForm.saved(bmdcOf(profileOf(page)), bmdc);
                        },
                    },
                );

                return;
            case 'give':
            case 'remove':
                run(
                    {
                        method: 'put',
                        url: actions.setRoles ?? '',
                        data: {
                            roles:
                                pending.kind === 'give'
                                    ? [...roles.codes, pending.role.code]
                                    : roles.codes.filter(
                                          (code) => code !== pending.role.code,
                                      ),
                            rolesVersion: roles.rolesVersion,
                            reason,
                        },
                    },
                    callbacks,
                );

                return;
            case 'phone':
                run(
                    {
                        method: 'post',
                        url: actions.changePhone ?? '',
                        data: {
                            phone: phone.value,
                            phoneAgain: phoneAgain.value,
                            reason,
                        },
                    },
                    {
                        ...callbacks,
                        onSuccess: () => {
                            close();
                            setPhone(emptyPhone);
                            setPhoneAgain(emptyPhone);
                        },
                    },
                );

                return;
            default: {
                const url = {
                    lock: actions.lock,
                    unlock: actions.unlock,
                    reset: actions.resetSecondStep,
                    reopen: actions.reopenInvite,
                }[pending.kind];

                run(
                    {
                        method: 'post',
                        url: url ?? '',
                        data: { reason },
                    },
                    callbacks,
                );
            }
        }
    };

    const dialogText = (): {
        title: string;
        description?: ReactNode;
        confirmLabel: string;
        tone?: 'confirm' | 'danger';
    } => {
        switch (pending?.kind) {
            case 'profile':
                return {
                    title: t('admin_staff.profile.confirm'),
                    confirmLabel: t('admin_common.save_change'),
                };
            case 'bmdc':
                return {
                    title: t('admin_staff.bmdc.confirm'),
                    description: bmdc.trim(),
                    confirmLabel: t('admin_common.save_change'),
                };
            case 'give':
                return {
                    title: t('admin_staff.roles.give.title', {
                        role: roleName(pending.role),
                    }),
                    confirmLabel: t('admin_staff.roles.give'),
                };
            case 'remove':
                return {
                    title: t('admin_staff.roles.remove.title', {
                        role: roleName(pending.role),
                    }),
                    confirmLabel: t('admin_staff.roles.remove'),
                    tone: 'danger',
                };
            case 'phone':
                return {
                    title: t('admin_staff.phone.confirm.title', {
                        phone: phone.value ?? '',
                    }),
                    description: t('admin_staff.phone.body'),
                    confirmLabel: t('admin_staff.phone.change'),
                };
            case 'lock':
                return {
                    title: t('admin_staff.lock.title', { name }),
                    description: t('admin_staff.lock.body'),
                    confirmLabel: t('admin_staff.lock'),
                    tone: 'danger',
                };
            case 'unlock':
                return {
                    title: t('admin_staff.unlock.title', { name }),
                    confirmLabel: t('admin_staff.unlock'),
                };
            case 'reset':
                return {
                    title: t('admin_staff.reset.title', { name }),
                    description: t('admin_staff.reset.body'),
                    confirmLabel: t('admin_staff.reset'),
                    tone: 'danger',
                };
            case 'reopen':
                return {
                    title: t('admin_staff.reopen.title', { name }),
                    confirmLabel: t('admin_staff.reopen'),
                };
            default:
                return { title: '', confirmLabel: '' };
        }
    };

    const text = dialogText();

    const checkPhone = () => {
        const problem = phonePairProblem(phone, phoneAgain);

        if (problem) {
            setPhoneError({
                field:
                    problem === 'admin_staff.error.phone_invalid'
                        ? 'phone'
                        : 'phoneAgain',
                message: t(problem),
            });

            return;
        }

        setPhoneError(null);
        setPhoneOpen(false);
        setPending({ kind: 'phone' });
    };

    return (
        <AdminPage
            title={name}
            description={[profile.title, profile.phoneMasked]
                .filter(Boolean)
                .join(' · ')}
            back={{ href: actions.back, label: t('admin_common.back') }}
            actions={
                <Button variant="secondary" icon={History} asChild>
                    <Link href={actions.history}>
                        {t('admin_common.history')}
                    </Link>
                </Button>
            }
            dialog={dialog}
        >
            {isSelf ? (
                <Alert tone="info" title={t('admin_staff.self')} />
            ) : null}
            {approvals.length > 0 ? (
                <AdminCard
                    title={t('admin_staff.approval.title')}
                    actions={
                        <Button variant="secondary" asChild>
                            <Link href={actions.approvals}>
                                {t('admin_staff.approval.list_title')}
                            </Link>
                        </Button>
                    }
                >
                    <StaffApprovalList
                        rows={approvals}
                        run={run}
                        showAccount={false}
                    />
                </AdminCard>
            ) : null}
            <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <AdminCard
                    title={t('admin_staff.profile.title')}
                    actions={
                        profile.isSample ? (
                            <Badge tone="sample">
                                {t('common.badge.sample')}
                            </Badge>
                        ) : null
                    }
                >
                    {names.outdated ? (
                        <ChangedElsewhere onReload={names.refill} />
                    ) : null}
                    <FormField label={t('admin_staff.field.name')}>
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={80}
                                value={displayName}
                                onChange={(event) =>
                                    names.setTyped((current) => ({
                                        ...current,
                                        displayName: event.target.value,
                                    }))
                                }
                            />
                        )}
                    </FormField>
                    <FormField label={t('admin_staff.field.title')}>
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={80}
                                value={title}
                                onChange={(event) =>
                                    names.setTyped((current) => ({
                                        ...current,
                                        title: event.target.value,
                                    }))
                                }
                            />
                        )}
                    </FormField>
                    <Button
                        icon={Save}
                        className="self-start"
                        disabled={displayName.trim() === '' || !names.touched}
                        onClick={() => setPending({ kind: 'profile' })}
                    >
                        {t('admin_staff.profile.save')}
                    </Button>
                </AdminCard>
                <AdminCard title={t('admin_staff.account.title')}>
                    <dl className="flex flex-col gap-2 text-body">
                        <div className="flex flex-wrap justify-between gap-2">
                            <dt className="text-text-secondary">
                                {t('admin_staff.column.status')}
                            </dt>
                            <dd className="text-text-primary">
                                {t(`admin_staff.status.${profile.status}`)}
                            </dd>
                        </div>
                        <div className="flex flex-wrap justify-between gap-2">
                            <dt className="text-text-secondary">
                                {t('admin_staff.column.two_step')}
                            </dt>
                            <dd className="text-text-primary">
                                {secondStep.enrolled && secondStep.method
                                    ? t(
                                          `admin_staff.second_step.method.${secondStep.method}`,
                                      )
                                    : t('admin_staff.second_step.not_set')}
                            </dd>
                        </div>
                    </dl>
                    {secondStep.enrolUntil ? (
                        <p className="text-small text-text-secondary">
                            {t('admin_staff.second_step.window', {
                                when: format.dateTime(secondStep.enrolUntil),
                            })}
                        </p>
                    ) : null}
                    <div className="flex flex-wrap gap-2">
                        {actions.lock ? (
                            <Button
                                variant="secondary"
                                icon={Lock}
                                onClick={() => setPending({ kind: 'lock' })}
                            >
                                {t('admin_staff.lock')}
                            </Button>
                        ) : null}
                        {actions.unlock ? (
                            <Button
                                variant="secondary"
                                icon={LockOpen}
                                onClick={() => setPending({ kind: 'unlock' })}
                            >
                                {t('admin_staff.unlock')}
                            </Button>
                        ) : null}
                        {actions.resetSecondStep ? (
                            <Button
                                variant="secondary"
                                icon={KeyRound}
                                onClick={() => setPending({ kind: 'reset' })}
                            >
                                {t('admin_staff.reset')}
                            </Button>
                        ) : null}
                        {actions.reopenInvite ? (
                            <Button
                                variant="secondary"
                                onClick={() => setPending({ kind: 'reopen' })}
                            >
                                {t('admin_staff.reopen')}
                            </Button>
                        ) : null}
                    </div>
                </AdminCard>
                {actions.setRoles ? (
                    <AdminCard title={t('admin_staff.roles.title')}>
                        {openGrant ? (
                            <p className="flex flex-wrap items-center gap-x-2 text-body text-text-secondary">
                                <span>
                                    {t('admin_staff.roles.waiting', {
                                        roles: (openGrant.roleCodes ?? []).join(
                                            ', ',
                                        ),
                                    })}
                                </span>
                                <Link
                                    href={`${actions.approvals}#approval-${openGrant.approvalId}`}
                                    className="text-text-link underline-offset-4 hover:underline"
                                >
                                    {t('admin_staff.roles.see_request')}
                                </Link>
                            </p>
                        ) : null}
                        <ul className="flex flex-col divide-y divide-border-default">
                            {roleOptions.map((role) => {
                                const held = roles.codes.includes(role.code);
                                const blocked =
                                    !held &&
                                    role.needsEnrolment &&
                                    !secondStep.enrolled;
                                const label = held
                                    ? t('admin_staff.roles.remove')
                                    : t('admin_staff.roles.give');

                                return (
                                    <li
                                        key={role.code}
                                        className="flex flex-wrap items-center justify-between gap-3 py-3"
                                    >
                                        <span className="flex min-w-0 flex-col gap-0.5">
                                            <span className="flex flex-wrap items-center gap-2 text-body-strong text-text-primary">
                                                {roleName(role)}
                                                {held ? (
                                                    <Badge tone="success">
                                                        {t(
                                                            'admin_staff.roles.held',
                                                        )}
                                                    </Badge>
                                                ) : null}
                                            </span>
                                            {blocked ? (
                                                <span className="text-small text-text-secondary">
                                                    {t(
                                                        'admin_staff.roles.needs_enrolment',
                                                    )}
                                                </span>
                                            ) : null}
                                        </span>
                                        <Button
                                            size="sm"
                                            variant="secondary"
                                            aria-label={`${label}: ${roleName(role)}`}
                                            disabled={blocked}
                                            onClick={() =>
                                                setPending({
                                                    kind: held
                                                        ? 'remove'
                                                        : 'give',
                                                    role,
                                                })
                                            }
                                        >
                                            {label}
                                        </Button>
                                    </li>
                                );
                            })}
                        </ul>
                    </AdminCard>
                ) : null}
                {roles.closedReason === 'partner_account' ? (
                    <AdminCard title={t('admin_staff.roles.title')}>
                        <p className="text-body text-text-secondary">
                            {t('admin_staff.roles.partner_note')}
                        </p>
                    </AdminCard>
                ) : null}
                {actions.setBmdc ? (
                    <AdminCard title={t('admin_staff.bmdc.title')}>
                        {bmdcForm.outdated ? (
                            <ChangedElsewhere onReload={bmdcForm.refill} />
                        ) : null}
                        <FormField
                            label={t('admin_staff.bmdc.title')}
                            hint={t('admin_staff.bmdc.hint')}
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    maxLength={20}
                                    autoCapitalize="characters"
                                    value={bmdc}
                                    onChange={(event) =>
                                        bmdcForm.setTyped(
                                            event.target.value.toUpperCase(),
                                        )
                                    }
                                />
                            )}
                        </FormField>
                        <Button
                            icon={Save}
                            className="self-start"
                            disabled={!bmdcForm.touched}
                            onClick={() => setPending({ kind: 'bmdc' })}
                        >
                            {t('admin_staff.bmdc.save')}
                        </Button>
                    </AdminCard>
                ) : null}
                {actions.changePhone ? (
                    <AdminCard title={t('admin_staff.phone.title')}>
                        <p className="text-body text-text-primary">
                            {t('admin_staff.phone.current', {
                                phone: profile.phoneMasked,
                            })}
                        </p>
                        <p className="text-small text-text-secondary">
                            {t('admin_staff.phone.body')}
                        </p>
                        <Button
                            variant="secondary"
                            icon={Phone}
                            className="self-start"
                            onClick={() => setPhoneOpen(true)}
                        >
                            {t('admin_staff.phone.change')}
                        </Button>
                    </AdminCard>
                ) : null}
            </div>
            {actions.changePhone ? (
                <Sheet
                    open={phoneOpen}
                    onOpenChange={setPhoneOpen}
                    title={t('admin_staff.phone.change')}
                    description={t('admin_staff.phone.body')}
                    footer={
                        <Button onClick={checkPhone}>
                            {t('admin_staff.invite.continue')}
                        </Button>
                    }
                >
                    <div className="flex flex-col gap-4 px-4">
                        <FormField
                            label={t('admin_staff.phone.new')}
                            error={
                                phoneError?.field === 'phone'
                                    ? phoneError.message
                                    : undefined
                            }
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
                            label={t('admin_staff.phone.new_again')}
                            error={
                                phoneError?.field === 'phoneAgain'
                                    ? phoneError.message
                                    : undefined
                            }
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
                    </div>
                </Sheet>
            ) : null}
            <ConfirmDialog
                open={pending !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        close();
                    }
                }}
                tone={text.tone}
                title={text.title}
                description={text.description}
                confirmLabel={text.confirmLabel}
                busy={busy}
                reasonRequired={{
                    minLength: 1,
                    maxLength: 500,
                    label: t('admin_common.reason.label'),
                }}
                onConfirm={confirm}
            >
                {waitsForSecondAdmin ? (
                    <Alert
                        tone="info"
                        title={t('admin_staff.approval.needs_second_admin')}
                    />
                ) : null}
                {grantWaits ? (
                    <Alert
                        tone="info"
                        title={t('admin_staff.roles.waits_second_admin')}
                    />
                ) : null}
            </ConfirmDialog>
        </AdminPage>
    );
}
