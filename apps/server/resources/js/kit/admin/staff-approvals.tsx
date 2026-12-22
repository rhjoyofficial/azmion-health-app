// The requests that wait for a second admin (WP-09 security review 19 Dec, departure FIX-1): a
// phone change or a second step reset of an admin account, and new roles with admin power (the
// owner's decision B, with the role codes asked for). Each row says what is asked, by whom,
// for which account and until when; the admin sees only the buttons they may use (approve and
// refuse for another admin, cancel for the one who asked). Approve and refuse ask for a fresh
// step-up through `run`; the server checks every rule again. Used on the list page and on the
// account's own page. Approving a phone change needs the full new number, asked of the staff
// member on a number already known (the row shows only the masked number); the server compares it.
// A request whose requester is locked or no longer an admin cannot be approved (the server sends
// requesterInactive and no approveUrl): the row says why and offers Refuse only (WP-09 follow-up 2).
import { Link } from '@inertiajs/react';
import { Check, X } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import type { StaffApprovalRow } from '@/types/admin-pages';

type Pending = { row: StaffApprovalRow; kind: 'approve' | 'refuse' | 'cancel' };

export function StaffApprovalList({
    rows,
    run,
    showAccount = true,
}: {
    rows: StaffApprovalRow[];
    run: RunAction;
    /** The account's name and link (the list page); off on the account's own page. */
    showAccount?: boolean;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [pending, setPending] = useState<Pending | null>(null);
    const [busy, setBusy] = useState(false);
    const [phone, setPhone] = useState<string | null>(null);
    const [phoneError, setPhoneError] = useState<string | undefined>();

    const choose = (next: Pending | null) => {
        setPending(next);
        setPhone(null);
        setPhoneError(undefined);
    };
    const asksNumber =
        pending?.kind === 'approve' &&
        pending.row.action === 'staff_phone_change';

    if (rows.length === 0) {
        return (
            <p className="text-body text-text-secondary">
                {t('admin_staff.approval.empty')}
            </p>
        );
    }

    const confirm = () => {
        if (!pending) {
            return;
        }
        const url = {
            approve: pending.row.approveUrl,
            refuse: pending.row.refuseUrl,
            cancel: pending.row.cancelUrl,
        }[pending.kind];
        if (asksNumber && phone === null) {
            setPhoneError(t('admin_staff.approval.phone_required'));
            return;
        }
        setBusy(true);
        run(
            {
                method: 'post',
                url: url ?? '',
                data: asksNumber && phone !== null ? { phone } : {},
            },
            {
                onSuccess: () => choose(null),
                onDeferred: () => choose(null),
                onError: (errors) => {
                    if (asksNumber && errors.phone) {
                        setPhoneError(errors.phone);
                        return;
                    }
                    choose(null);
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <>
            <ul className="flex flex-col gap-3">
                {rows.map((row) => (
                    <li
                        key={row.approvalId}
                        id={`approval-${row.approvalId}`}
                        className="flex flex-wrap items-start justify-between gap-3 rounded-md border border-border-default p-4"
                    >
                        <div className="flex min-w-0 flex-col gap-1">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="text-label text-text-primary">
                                    {t(
                                        `admin_staff.approval.action.${row.action}`,
                                    )}
                                </span>
                                {row.newPhoneMasked ? (
                                    <Badge tone="neutral">
                                        {row.newPhoneMasked}
                                    </Badge>
                                ) : null}
                            </div>
                            {row.roleCodes ? (
                                <p className="text-body text-text-primary">
                                    {t('admin_staff.approval.roles_asked', {
                                        roles: row.roleCodes.join(', '),
                                    })}
                                </p>
                            ) : null}
                            {showAccount ? (
                                <Link
                                    href={row.targetUrl}
                                    className="text-body text-text-link underline-offset-4 hover:underline"
                                >
                                    {row.targetName}
                                </Link>
                            ) : null}
                            <p className="text-small text-text-secondary">
                                {t('admin_staff.approval.asked_by', {
                                    name: row.requestedByName,
                                })}
                                {' · '}
                                {t('admin_staff.approval.expires', {
                                    time: format.dateTime(row.expiresAt),
                                })}
                            </p>
                            <p className="text-small text-text-secondary">
                                {row.reason}
                            </p>
                            {row.requesterInactive ? (
                                <p className="text-small text-text-warning">
                                    {t(
                                        'admin_staff.approval.requester_inactive',
                                    )}
                                </p>
                            ) : null}
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            {row.approveUrl && !row.requesterInactive ? (
                                <Button
                                    icon={Check}
                                    onClick={() =>
                                        choose({ row, kind: 'approve' })
                                    }
                                >
                                    {t('admin_staff.approval.approve')}
                                </Button>
                            ) : null}
                            {row.refuseUrl ? (
                                <Button
                                    variant="secondary"
                                    icon={X}
                                    onClick={() =>
                                        choose({ row, kind: 'refuse' })
                                    }
                                >
                                    {t('admin_staff.approval.refuse')}
                                </Button>
                            ) : null}
                            {row.cancelUrl ? (
                                <Button
                                    variant="secondary"
                                    onClick={() =>
                                        choose({ row, kind: 'cancel' })
                                    }
                                >
                                    {t('admin_staff.approval.cancel')}
                                </Button>
                            ) : null}
                        </div>
                    </li>
                ))}
            </ul>
            <ConfirmDialog
                open={pending !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        choose(null);
                    }
                }}
                tone={pending?.kind === 'approve' ? 'danger' : 'confirm'}
                title={
                    pending
                        ? t(`admin_staff.approval.confirm_${pending.kind}`)
                        : ''
                }
                description={
                    pending
                        ? `${t(`admin_staff.approval.action.${pending.row.action}`)} · ${pending.row.targetName}`
                        : undefined
                }
                confirmLabel={
                    pending ? t(`admin_staff.approval.${pending.kind}`) : ''
                }
                busy={busy}
                onConfirm={confirm}
            >
                {asksNumber ? (
                    <FormField
                        label={t('admin_staff.approval.phone_label')}
                        hint={t('admin_staff.approval.phone_hint')}
                        error={phoneError}
                    >
                        {(control) => (
                            <PhoneInput
                                {...control}
                                value={phone}
                                onValueChange={(result) => {
                                    setPhone(result.value ?? null);
                                    setPhoneError(undefined);
                                }}
                            />
                        )}
                    </FormField>
                ) : null}
            </ConfirmDialog>
        </>
    );
}
