// AD-07 roles list (plan-WP-09 decisions 29, 32; Figma AD-07, the left card as a table): every
// role as a permission set, its name in the page language, its code, kind and holders. "Duplicate
// role" copies a staff-kind role into a custom role (never ADM, whose set is fixed, never a
// patient-side or doctor role) with a code, both names and a reason, behind a step-up.
import { Link } from '@inertiajs/react';
import { Copy } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { Sheet } from '@/kit/feedback/sheet';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { RoleRow, RolesIndexPageProps } from '@/types/admin-pages';

const KINDS = ['staff', 'patient', 'doctor', 'partner'];

type DuplicateForm = {
    sourceRoleId: string;
    code: string;
    nameBn: string;
    nameEn: string;
    reason: string;
};

const blank: DuplicateForm = {
    sourceRoleId: '',
    code: '',
    nameBn: '',
    nameEn: '',
    reason: '',
};

export default function RolesIndex({ roles, actions }: RolesIndexPageProps) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [open, setOpen] = useState(false);
    const [form, setForm] = useState<DuplicateForm>(blank);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const nameOf = (role: Pick<RoleRow, 'nameBn' | 'nameEn'>) =>
        locale === 'bn' ? role.nameBn : role.nameEn;
    const total = 'total' in roles.meta ? roles.meta.total : roles.data.length;
    const sources = roles.data.filter(
        (role) => role.accountKind === 'staff' && role.code !== 'ADM',
    );

    const columns: Column<RoleRow>[] = [
        {
            key: 'name',
            header: t('admin_roles.column.name'),
            priority: 1,
            cell: (role) => (
                <Link
                    href={role.showUrl}
                    className="text-body-strong text-text-link underline-offset-4 hover:underline"
                >
                    {nameOf(role)}
                </Link>
            ),
        },
        {
            key: 'code',
            header: t('admin_roles.column.code'),
            priority: 2,
            cell: (role) => <span className="text-mono">{role.code}</span>,
        },
        {
            key: 'kind',
            header: t('admin_roles.column.kind'),
            cell: (role) =>
                KINDS.includes(role.accountKind)
                    ? t(`admin_roles.kind.${role.accountKind}`)
                    : role.accountKind,
        },
        {
            key: 'holders',
            header: t('admin_roles.column.holders'),
            align: 'end',
            priority: 3,
            cell: (role) =>
                t('admin_roles.holders', {
                    count: format.number(role.holderCount),
                }),
        },
        {
            key: 'type',
            header: t('admin_roles.column.type'),
            cell: (role) =>
                role.isSystem ? (
                    <Badge>{t('admin_roles.type.system')}</Badge>
                ) : (
                    <Badge tone="primary">{t('admin_roles.type.custom')}</Badge>
                ),
        },
    ];

    const set = (field: keyof DuplicateForm, value: string) =>
        setForm((current) => ({ ...current, [field]: value }));

    const submit = () => {
        run(
            { method: 'post', url: actions.duplicate, data: { ...form } },
            {
                onSuccess: () => {
                    setOpen(false);
                    setForm(blank);
                    setErrors({});
                },
                onError: (next) =>
                    setErrors(
                        Object.fromEntries(
                            Object.entries(next).map(([key, value]) => [
                                key,
                                String(value),
                            ]),
                        ),
                    ),
                onFinish: () => setBusy(false),
            },
        );
        setBusy(true);
    };

    return (
        <AdminPage
            title={t('admin_roles.title')}
            description={t('admin_roles.description', { count: total })}
            actions={
                <Button
                    variant="secondary"
                    icon={Copy}
                    onClick={() => setOpen(true)}
                >
                    {t('admin_roles.duplicate')}
                </Button>
            }
            dialog={dialog}
        >
            <DataTable
                prop="roles"
                data={roles}
                columns={columns}
                caption={t('admin_roles.list.caption')}
                captionHidden
                getRowId={(role) => role.id}
            />
            <Sheet
                open={open}
                onOpenChange={setOpen}
                title={t('admin_roles.duplicate')}
                description={t('admin_roles.duplicate.description')}
                footer={
                    <Button loading={busy} onClick={submit}>
                        {t('admin_roles.duplicate.submit')}
                    </Button>
                }
            >
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        submit();
                    }}
                >
                    <FormField
                        label={t('admin_roles.duplicate.source')}
                        error={errors.sourceRoleId}
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={form.sourceRoleId}
                                onChange={(event) =>
                                    set('sourceRoleId', event.target.value)
                                }
                                options={sources.map((role) => ({
                                    value: role.id,
                                    label: `${nameOf(role)} (${role.code})`,
                                }))}
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_roles.duplicate.code')}
                        hint={t('admin_roles.duplicate.code_hint')}
                        error={errors.code}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                value={form.code}
                                autoCapitalize="characters"
                                maxLength={8}
                                onChange={(event) =>
                                    set(
                                        'code',
                                        event.target.value.toUpperCase(),
                                    )
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_roles.duplicate.name_en')}
                        error={errors.nameEn}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                value={form.nameEn}
                                onChange={(event) =>
                                    set('nameEn', event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_roles.duplicate.name_bn')}
                        error={errors.nameBn}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                lang="bn"
                                value={form.nameBn}
                                onChange={(event) =>
                                    set('nameBn', event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_common.reason.label')}
                        hint={t('admin_common.reason.hint')}
                        error={errors.reason}
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                maxLength={500}
                                value={form.reason}
                                onChange={(event) =>
                                    set('reason', event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <p className="text-small text-text-secondary">
                        {t('admin_common.step_up.note')}
                    </p>
                </form>
            </Sheet>
        </AdminPage>
    );
}
