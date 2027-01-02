// AD-08 staff list (plan-WP-09 decisions 36 to 38, CR-05; Figma AD-08). Real names, masked
// phones, roles, the two-step column (always "Required (role)" for staff: it can never be off),
// status and the first sign-in still waiting. The list opens for ADM and OPS (one key, decision
// 46); the server sends the detail link and the invite only to ADM, and the lock and unlock
// links per row that the person may use. Filters go through the URL (ListQuery). Last sign-in
// comes from users.last_login_at (WP-09 step 4 F-A5); AD-08's Export and bulk tick column wait
// for the export jobs of WP-24.
import { Link } from '@inertiajs/react';
import { Lock, LockOpen, UserPlus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { StaffInviteForm } from '@/kit/admin/staff-invite-form';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { StaffIndexPageProps, StaffRow } from '@/types/admin-pages';

const STATUS_TONE: Record<StaffRow['status'], BadgeTone> = {
    active: 'success',
    locked: 'danger',
    frozen: 'warning',
};

export default function StaffIndex({
    staff,
    roleOptions,
    actions,
}: StaffIndexPageProps) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [inviting, setInviting] = useState(false);
    const [pending, setPending] = useState<{
        kind: 'lock' | 'unlock';
        row: StaffRow;
        url: string;
    } | null>(null);
    const [busy, setBusy] = useState(false);
    const roleName = (code: string) => {
        // Nobody gives this role here, so it is not among the options: the desk of a partner opens its own logins.
        if (code === 'PU') {
            return t('admin_staff.role.partner_user');
        }

        const role = roleOptions.find((option) => option.code === code);

        return role ? (locale === 'bn' ? role.nameBn : role.nameEn) : code;
    };

    const filters: FilterDef[] = [
        { kind: 'search', name: 'q', label: t('admin_staff.filter.q') },
        {
            kind: 'select',
            name: 'role',
            label: t('admin_staff.filter.role'),
            options: roleOptions.map((role) => ({
                value: role.code,
                label: locale === 'bn' ? role.nameBn : role.nameEn,
            })),
        },
        {
            kind: 'select',
            name: 'status',
            label: t('admin_staff.filter.status'),
            options: (['active', 'locked', 'frozen'] as const).map(
                (status) => ({
                    value: status,
                    label: t(`admin_staff.status.${status}`),
                }),
            ),
        },
    ];

    const columns: Column<StaffRow>[] = [
        {
            key: 'member',
            header: t('admin_staff.column.member'),
            priority: 1,
            cell: (row) => (
                <div className="flex min-w-0 flex-col gap-0.5">
                    <span className="flex flex-wrap items-center gap-2">
                        {row.showUrl ? (
                            <Link
                                href={row.showUrl}
                                className="text-body-strong text-text-link underline-offset-4 hover:underline"
                            >
                                {row.displayName}
                            </Link>
                        ) : (
                            <span className="text-body-strong text-text-primary">
                                {row.displayName}
                            </span>
                        )}
                        {row.isSample ? (
                            <Badge tone="sample">
                                {t('common.badge.sample')}
                            </Badge>
                        ) : null}
                    </span>
                    {row.title ? (
                        <span className="text-small text-text-secondary">
                            {row.title}
                        </span>
                    ) : null}
                </div>
            ),
        },
        {
            key: 'phone',
            header: t('admin_staff.column.phone'),
            cell: (row) => <span className="text-mono">{row.phoneMasked}</span>,
        },
        {
            key: 'roles',
            header: t('admin_staff.column.roles'),
            priority: 2,
            cell: (row) => row.roles.map(roleName).join(', '),
        },
        {
            key: 'two_step',
            header: t('admin_staff.column.two_step'),
            cell: (row) => (
                <span className="flex flex-col gap-0.5">
                    <span>{t('admin_staff.two_step.required')}</span>
                    {row.enrolled ? null : (
                        <span className="text-small text-text-warning">
                            {t('admin_staff.waiting')}
                        </span>
                    )}
                </span>
            ),
        },
        {
            key: 'status',
            header: t('admin_staff.column.status'),
            priority: 3,
            cell: (row) => (
                <Badge
                    tone={STATUS_TONE[row.status]}
                    className="whitespace-nowrap"
                >
                    {t(`admin_staff.status.${row.status}`)}
                </Badge>
            ),
        },
        {
            key: 'last_sign_in',
            header: t('admin_staff.column.last_sign_in'),
            cell: (row) =>
                row.lastSignInAt === null ? (
                    <span className="text-text-secondary">
                        {t('admin_staff.last_sign_in.never')}
                    </span>
                ) : (
                    // One line: the time never breaks before "am" or "pm".
                    <span className="whitespace-nowrap">
                        {format.dateTime(row.lastSignInAt)}
                    </span>
                ),
        },
        {
            key: 'actions',
            header: t('admin_staff.column.actions'),
            align: 'end',
            cell: (row) => {
                const lock = actions.lock[row.userId];
                const unlock = actions.unlock[row.userId];

                return (
                    <span className="flex justify-end gap-2">
                        {lock ? (
                            <Button
                                size="sm"
                                variant="secondary"
                                icon={Lock}
                                onClick={() =>
                                    setPending({ kind: 'lock', row, url: lock })
                                }
                            >
                                {t('admin_staff.lock')}
                            </Button>
                        ) : null}
                        {unlock ? (
                            <Button
                                size="sm"
                                variant="secondary"
                                icon={LockOpen}
                                onClick={() =>
                                    setPending({
                                        kind: 'unlock',
                                        row,
                                        url: unlock,
                                    })
                                }
                            >
                                {t('admin_staff.unlock')}
                            </Button>
                        ) : null}
                    </span>
                );
            },
        },
    ];

    return (
        <AdminPage
            title={t('admin_staff.title')}
            description={t('admin_staff.description')}
            actions={
                actions.invite ? (
                    <Button icon={UserPlus} onClick={() => setInviting(true)}>
                        {t('admin_staff.invite')}
                    </Button>
                ) : null
            }
            dialog={dialog}
        >
            <DataTable
                prop="staff"
                data={staff}
                columns={columns}
                filters={filters}
                caption={t('admin_staff.list.caption')}
                captionHidden
                getRowId={(row) => row.userId}
                empty={{
                    title: t('admin_staff.empty.title'),
                    message: t('admin_staff.empty.message'),
                    action: actions.invite ? (
                        <Button
                            icon={UserPlus}
                            onClick={() => setInviting(true)}
                        >
                            {t('admin_staff.invite')}
                        </Button>
                    ) : undefined,
                }}
            />
            {actions.invite ? (
                <StaffInviteForm
                    open={inviting}
                    onOpenChange={setInviting}
                    url={actions.invite}
                    roleOptions={roleOptions}
                />
            ) : null}
            <ConfirmDialog
                open={pending !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPending(null);
                    }
                }}
                tone={pending?.kind === 'lock' ? 'danger' : 'confirm'}
                title={
                    pending
                        ? t(`admin_staff.${pending.kind}.title`, {
                              name: pending.row.displayName,
                          })
                        : ''
                }
                description={
                    pending?.kind === 'lock'
                        ? t('admin_staff.lock.body')
                        : undefined
                }
                confirmLabel={
                    pending?.kind === 'unlock'
                        ? t('admin_staff.unlock')
                        : t('admin_staff.lock')
                }
                busy={busy}
                reasonRequired={{
                    minLength: 1,
                    maxLength: 500,
                    label: t('admin_common.reason.label'),
                }}
                onConfirm={(reason) => {
                    if (!pending) {
                        return;
                    }

                    setBusy(true);
                    run(
                        {
                            method: 'post',
                            url: pending.url,
                            data: { reason },
                        },
                        {
                            onSuccess: () => setPending(null),
                            onDeferred: () => setPending(null),
                            onError: () => setPending(null),
                            onFinish: () => setBusy(false),
                        },
                    );
                }}
            />
        </AdminPage>
    );
}
