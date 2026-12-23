// AD-07 one role's permission set (plan-WP-09 decisions 29 to 33, 55; Figma AD-07, the right
// card). The ticks start from what the role holds; Save sends only the keys to add and to remove
// (never the full list, decision 33), the role version (decision 53) and a reason, behind a
// step-up. The admin role is read-only (decision 29). A custom role nobody ever held can be
// deleted. A stale save comes back as `stale_write` and the page is visited again by Inertia.
// The ticks and the version they stand on are one snapshot (kit/data/versioned-form): a right that
// another admin gave meanwhile is never taken away by old ticks under the new version.
import { History, Save, Trash2 } from 'lucide-react';
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { ChangedElsewhere, useVersionedForm } from '@/kit/data/versioned-form';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { PermissionMatrix } from '@/kit/admin/permission-matrix';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { RoleShowPageProps } from '@/types/admin-pages';

/** The rights the role holds, in the fixed order of the page. */
const heldBy = (permissions: RoleShowPageProps['permissions']) =>
    permissions.filter((row) => row.granted).map((row) => row.key);

const sameRights = (a: string[], b: string[]) =>
    a.length === b.length && a.every((key) => b.includes(key));

export default function RoleShow({
    role,
    version,
    permissions,
    actions,
}: RoleShowPageProps) {
    const { t, locale } = useI18n();
    const { run, dialog } = useAdminRun();
    const held = heldBy(permissions);
    const form = useVersionedForm({ version, values: held }, sameRights);
    const granted = new Set(held);
    const checked = new Set(form.typed);
    const [confirm, setConfirm] = useState<'save' | 'delete' | null>(null);
    const [busy, setBusy] = useState(false);
    const name = locale === 'bn' ? role.nameBn : role.nameEn;
    const readOnly = role.isFixed || actions.savePermissions === null;
    const add = permissions
        .filter((row) => checked.has(row.key) && !granted.has(row.key))
        .map((row) => row.key);
    const remove = permissions
        .filter((row) => !checked.has(row.key) && granted.has(row.key))
        .map((row) => row.key);
    const changed = add.length + remove.length > 0;

    const send = (
        method: 'put' | 'delete',
        url: string,
        data: Record<string, unknown>,
    ) => {
        setBusy(true);
        run(
            { method, url, data },
            {
                onSuccess: () => setConfirm(null),
                onDeferred: () => setConfirm(null),
                onError: () => setConfirm(null),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <AdminPage
            title={name}
            description={
                role.basedOn
                    ? t('admin_roles.based_on', {
                          name:
                              locale === 'bn'
                                  ? role.basedOn.nameBn
                                  : role.basedOn.nameEn,
                      })
                    : t('admin_roles.matrix.description')
            }
            back={{ href: actions.back, label: t('admin_common.back') }}
            actions={
                <>
                    <Button variant="secondary" icon={History} asChild>
                        <Link href={actions.history}>
                            {t('admin_common.history')}
                        </Link>
                    </Button>
                    {actions.delete ? (
                        <Button
                            variant="secondary"
                            icon={Trash2}
                            onClick={() => setConfirm('delete')}
                        >
                            {t('admin_roles.delete')}
                        </Button>
                    ) : null}
                    {readOnly ? null : (
                        <Button
                            icon={Save}
                            disabled={!changed || form.outdated}
                            onClick={() => setConfirm('save')}
                        >
                            {t('admin_roles.save')}
                        </Button>
                    )}
                </>
            }
            dialog={dialog}
        >
            <AdminCard
                title={t('admin_roles.matrix.title')}
                actions={
                    <>
                        <Badge className="text-mono">{role.code}</Badge>
                        {role.noHealthData ? (
                            <Badge tone="warning">
                                {t('admin_roles.matrix.never_health')}
                            </Badge>
                        ) : null}
                    </>
                }
            >
                {role.isFixed ? (
                    <Alert tone="info" title={t('admin_roles.matrix.fixed')}>
                        {t('admin_roles.matrix.fixed_body')}
                    </Alert>
                ) : null}
                {form.outdated && !readOnly ? (
                    <ChangedElsewhere onReload={form.refill} />
                ) : null}
                <PermissionMatrix
                    label={name}
                    permissions={permissions}
                    checked={checked}
                    readOnly={readOnly}
                    noHealthData={role.noHealthData}
                    onChange={(key, on) =>
                        form.setTyped((current) => [
                            ...current.filter((one) => one !== key),
                            ...(on ? [key] : []),
                        ])
                    }
                />
            </AdminCard>
            {actions.savePermissions ? (
                <ConfirmDialog
                    open={confirm === 'save'}
                    onOpenChange={(open) => setConfirm(open ? 'save' : null)}
                    title={t('admin_roles.save.title', { name })}
                    description={t('admin_roles.save.summary', {
                        added: add.length,
                        removed: remove.length,
                    })}
                    confirmLabel={t('admin_common.save_change')}
                    busy={busy}
                    reasonRequired={{
                        minLength: 1,
                        maxLength: 500,
                        label: t('admin_common.reason.label'),
                    }}
                    onConfirm={(reason) =>
                        send('put', actions.savePermissions ?? '', {
                            add,
                            remove,
                            version: form.version,
                            reason,
                        })
                    }
                />
            ) : null}
            {actions.delete ? (
                <ConfirmDialog
                    open={confirm === 'delete'}
                    onOpenChange={(open) => setConfirm(open ? 'delete' : null)}
                    tone="danger"
                    title={t('admin_roles.delete.title', { name })}
                    description={t('admin_roles.delete.body')}
                    confirmLabel={t('admin_roles.delete')}
                    busy={busy}
                    reasonRequired={{
                        minLength: 1,
                        maxLength: 500,
                        label: t('admin_common.reason.label'),
                    }}
                    onConfirm={(reason) =>
                        send('delete', actions.delete ?? '', { reason })
                    }
                />
            ) : null}
        </AdminPage>
    );
}
