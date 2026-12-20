// AD-34 Coverage areas (plan-WP-09 decisions 22 to 24; spec/06 AD-34). One level of the tree
// (divisions, or the children of `parent`), not a flat table (Figma item 14). Switches are
// collected on the page and saved in one coverage change with a reason (at most 500 areas); the
// server switches every upazila below a district or division and keeps the higher flags in step.
// Names and order are edited with the row version and a reason; delete only answers for an area
// nothing uses (409 otherwise); the BBS geocode file is checked first, then applied (it only adds).
import { Link, router } from '@inertiajs/react';
import { History, MapPinned, Pencil, Trash2, Upload } from 'lucide-react';
import { useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AreaTree } from '@/kit/admin/area-tree';
import { keepUnlessStale } from '@/kit/data/stale-write';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Sheet } from '@/kit/feedback/sheet';
import { StateBlock } from '@/kit/feedback/state-block';
import { fieldBox } from '@/kit/forms/field-styles';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import { cn } from '@/lib/utils';
import { index } from '@/routes/admin/areas';
import type { AreaNodeProp, AreasPageProps } from '@/types/admin-pages';

const MAX_CHANGES = 500;

function EditAreaSheet({
    node,
    onClose,
}: {
    node: AreaNodeProp | null;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const [nameBn, setNameBn] = useState(node?.nameBn ?? '');
    const [nameEn, setNameEn] = useState(node?.nameEn ?? '');
    const [sort, setSort] = useState(String(node?.sort ?? 0));
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const valid =
        nameBn.trim() !== '' &&
        nameEn.trim() !== '' &&
        /^[0-9]{1,4}$/.test(sort) &&
        reason.trim() !== '';

    return (
        <Sheet
            open={node !== null}
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
            title={t('admin_areas.edit.title')}
            description={t('admin_areas.edit.description')}
        >
            {node ? (
                <form
                    noValidate
                    className="flex flex-col gap-4 px-4"
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (!valid) {
                            return;
                        }

                        router.visit(node.updateUrl, {
                            method: 'patch',
                            data: {
                                nameBn: nameBn.trim(),
                                nameEn: nameEn.trim(),
                                sort: Number(sort),
                                version: node.version,
                                reason: reason.trim(),
                            },
                            preserveScroll: true,
                            preserveState: keepUnlessStale,
                            onStart: () => setBusy(true),
                            onFinish: () => setBusy(false),
                            onError: (sent) =>
                                setErrors(sent as Record<string, string>),
                            onSuccess: () => onClose(),
                        });
                    }}
                >
                    <FormField
                        label={t('admin_areas.edit.name_bn')}
                        error={errors.nameBn}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                lang="bn"
                                maxLength={100}
                                value={nameBn}
                                onChange={(event) =>
                                    setNameBn(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_areas.edit.name_en')}
                        error={errors.nameEn}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                lang="en"
                                maxLength={100}
                                value={nameEn}
                                onChange={(event) =>
                                    setNameEn(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_areas.edit.sort')}
                        hint={t('admin_areas.edit.sort_hint')}
                        error={errors.sort}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                inputMode="numeric"
                                maxLength={4}
                                value={sort}
                                onChange={(event) =>
                                    setSort(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_common.reason.label')}
                        hint={t('admin_common.reason.hint')}
                        error={errors.reason}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={3}
                                maxLength={500}
                                value={reason}
                                onChange={(event) =>
                                    setReason(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <p className="text-small text-text-secondary">
                        {t('admin_areas.edit.fixed', { code: node.code })}
                    </p>
                    <Button
                        type="submit"
                        className="self-start"
                        loading={busy}
                        disabled={!valid}
                    >
                        {t('admin_areas.edit.save')}
                    </Button>
                </form>
            ) : null}
        </Sheet>
    );
}

export default function AreasIndex({ nodes, parent, actions }: AreasPageProps) {
    const { t, locale } = useI18n();
    const { run, dialog } = useAdminRun();
    const fileId = useId();
    const [pending, setPending] = useState<Record<string, boolean>>({});
    const [confirming, setConfirming] = useState(false);
    const [editing, setEditing] = useState<AreaNodeProp | null>(null);
    const [deleting, setDeleting] = useState<AreaNodeProp | null>(null);
    const [file, setFile] = useState<File | null>(null);

    const nameOf = (node: { nameBn: string; nameEn: string }) =>
        locale === 'bn' ? node.nameBn : node.nameEn;
    const changes = Object.entries(pending).flatMap(([id, inCoverage]) => {
        const node = nodes.find((item) => item.id === id);

        return node
            ? [{ area_id: id, in_coverage: inCoverage, version: node.version }]
            : [];
    });
    const tooMany = changes.length > MAX_CHANGES;

    const toggle = (node: AreaNodeProp, inCoverage: boolean) =>
        setPending((current) => {
            const next = { ...current };

            if (inCoverage === node.inCoverage) {
                delete next[node.id];
            } else {
                next[node.id] = inCoverage;
            }

            return next;
        });

    const sendImport = (apply: boolean) => {
        if (!file) {
            return;
        }

        router.post(
            actions.import,
            { file, apply },
            { forceFormData: true, preserveScroll: true },
        );
    };

    return (
        <AdminPage
            title={t('admin_areas.title')}
            description={t('admin_areas.description')}
            actions={
                <Button
                    disabled={changes.length === 0 || tooMany}
                    onClick={() => setConfirming(true)}
                >
                    {t('admin_areas.save_coverage')}
                </Button>
            }
            dialog={dialog}
        >
            {parent ? (
                <nav
                    aria-label={t('admin_areas.where')}
                    className="flex flex-wrap items-center gap-2 text-body"
                >
                    <Link
                        href={index.url()}
                        className="text-text-link underline-offset-4 hover:underline"
                    >
                        {t('admin_areas.all_divisions')}
                    </Link>
                    <span aria-hidden className="text-text-muted">
                        /
                    </span>
                    <span aria-current="page" className="text-text-primary">
                        {nameOf(parent)}
                    </span>
                </nav>
            ) : null}

            {tooMany ? (
                <Alert tone="warning" title={t('admin_areas.too_many')} />
            ) : null}

            {nodes.length === 0 ? (
                <StateBlock
                    kind="empty"
                    icon={MapPinned}
                    title={t('admin_areas.empty.title')}
                    message={t('admin_areas.empty.message')}
                />
            ) : (
                <AreaTree
                    nodes={nodes}
                    pending={pending}
                    onToggle={toggle}
                    actions={(node) => {
                        const name = nameOf(node);

                        return (
                            <>
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    icon={Pencil}
                                    aria-label={t('admin_areas.edit.button', {
                                        name,
                                    })}
                                    onClick={() => setEditing(node)}
                                />
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    icon={Trash2}
                                    aria-label={t('admin_areas.delete.button', {
                                        name,
                                    })}
                                    onClick={() => setDeleting(node)}
                                />
                                <Link
                                    href={node.historyUrl}
                                    aria-label={t('admin_common.history_of', {
                                        name,
                                    })}
                                    className="inline-flex min-h-9 items-center px-2 text-text-link"
                                >
                                    <History aria-hidden className="size-4" />
                                </Link>
                            </>
                        );
                    }}
                />
            )}

            <AdminCard
                title={t('admin_areas.import.title')}
                description={t('admin_areas.import.description')}
            >
                <div className="flex flex-col gap-1.5">
                    <label
                        htmlFor={fileId}
                        className="text-label text-text-primary"
                    >
                        {t('admin_areas.import.file')}
                    </label>
                    <p
                        id={`${fileId}-hint`}
                        className="text-small text-text-secondary"
                    >
                        {t('admin_areas.import.hint')}
                    </p>
                    <input
                        id={fileId}
                        type="file"
                        accept=".csv,text/csv"
                        aria-describedby={`${fileId}-hint`}
                        className={cn(fieldBox, 'min-h-touch py-2')}
                        onChange={(event) =>
                            setFile(event.target.files?.[0] ?? null)
                        }
                    />
                </div>
                <div className="flex flex-wrap gap-3">
                    <Button
                        variant="secondary"
                        icon={Upload}
                        disabled={!file}
                        onClick={() => sendImport(false)}
                    >
                        {t('admin_areas.import.check')}
                    </Button>
                    <Button
                        variant="secondary"
                        disabled={!file}
                        onClick={() => sendImport(true)}
                    >
                        {t('admin_areas.import.apply')}
                    </Button>
                </div>
            </AdminCard>

            <ConfirmDialog
                open={confirming}
                onOpenChange={setConfirming}
                title={t('admin_areas.confirm.title')}
                description={t('admin_areas.confirm.body', {
                    n: changes.length,
                })}
                confirmLabel={t('admin_areas.save_coverage')}
                reasonRequired={{
                    minLength: 1,
                    maxLength: 500,
                    label: t('admin_common.reason.label'),
                }}
                onConfirm={(reason) =>
                    run(
                        {
                            method: 'put',
                            url: actions.coverage,
                            data: { changes, reason },
                        },
                        {
                            onSuccess: () => {
                                setConfirming(false);
                                setPending({});
                            },
                            onDeferred: () => setConfirming(false),
                        },
                    )
                }
            />

            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleting(null);
                    }
                }}
                tone="danger"
                title={t('admin_areas.delete.title', {
                    name: deleting ? nameOf(deleting) : '',
                })}
                description={t('admin_areas.delete.body')}
                confirmLabel={t('admin_areas.delete.confirm')}
                reasonRequired={{
                    minLength: 1,
                    maxLength: 500,
                    label: t('admin_common.reason.label'),
                }}
                onConfirm={(reason) => {
                    if (!deleting) {
                        return;
                    }

                    run(
                        {
                            method: 'delete',
                            url: deleting.deleteUrl,
                            data: { reason },
                        },
                        { onSuccess: () => setDeleting(null) },
                    );
                }}
            />

            <EditAreaSheet
                key={editing?.id ?? 'none'}
                node={editing}
                onClose={() => setEditing(null)}
            />
        </AdminPage>
    );
}
