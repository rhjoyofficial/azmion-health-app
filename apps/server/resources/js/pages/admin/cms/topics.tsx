// Blog topics (plan-WP-10 decision 22a): every topic with its two names, its order and the number of
// posts that use it. A topic is made active; its web address never changes. A topic a post uses is
// switched off, not deleted: the button is not there, and the server refuses it all the same
// (topic_in_use, said in the dialog). The edit sheet holds the row it was opened on, so the values and
// the row version it sends belong together. No approval step and no reason, like the order of a page.
import { router, usePage } from '@inertiajs/react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { keepUnlessStale } from '@/kit/data/stale-write';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Sheet } from '@/kit/feedback/sheet';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { CmsTopicRow, CmsTopicsPageProps } from '@/types/admin-pages';

const SLUG = /^[a-z0-9]+(-[a-z0-9]+)*$/;

const NAME_MAX = 60;

type Names = { nameBn: string; nameEn: string; sort: string };

/** What the server would refuse, in the same words; its own answer still counts. */
function problems(
    { nameBn, nameEn, sort }: Names,
    t: ReturnType<typeof useI18n>['t'],
): Record<string, string> {
    const found: Record<string, string> = {};
    const nameError = t('admin_cms.topics.name_error', { max: NAME_MAX });

    if (nameBn.trim() === '') {
        found.nameBn = nameError;
    }

    if (nameEn.trim() === '') {
        found.nameEn = nameError;
    }

    if (!/^[0-9]{1,4}$/.test(sort)) {
        found.sort = t('admin_cms.order.error');
    }

    return found;
}

/** The fields a new topic and a changed one share. */
function TopicFields({
    values,
    errors,
    onChange,
}: {
    values: Names;
    errors: Record<string, string>;
    onChange: (change: Partial<Names>) => void;
}) {
    const { t } = useI18n();

    return (
        <>
            {(['nameBn', 'nameEn'] as const).map((name) => (
                <FormField
                    key={name}
                    label={t(
                        name === 'nameBn'
                            ? 'admin_cms.topics.name_bn'
                            : 'admin_cms.topics.name_en',
                    )}
                    error={errors[name]}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            lang={name === 'nameBn' ? 'bn' : 'en'}
                            maxLength={NAME_MAX}
                            autoComplete="off"
                            value={values[name]}
                            onChange={(event) =>
                                onChange({ [name]: event.target.value })
                            }
                        />
                    )}
                </FormField>
            ))}
            <FormField
                label={t('admin_cms.topics.sort')}
                hint={t('admin_cms.order.help')}
                error={errors.sort}
                required
            >
                {(control) => (
                    <TextInput
                        {...control}
                        inputMode="numeric"
                        maxLength={4}
                        value={values.sort}
                        onChange={(event) =>
                            onChange({ sort: event.target.value })
                        }
                    />
                )}
            </FormField>
        </>
    );
}

function TopicForm({
    onSubmit,
    children,
}: {
    onSubmit: () => void;
    children: ReactNode;
}) {
    return (
        <form
            noValidate
            className="flex flex-col gap-4 px-4"
            onSubmit={(event) => {
                event.preventDefault();
                onSubmit();
            }}
        >
            {children}
        </form>
    );
}

function NewTopicForm({
    createUrl,
    onClose,
}: {
    createUrl: string;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const [slug, setSlug] = useState('');
    const [values, setValues] = useState<Names>({
        nameBn: '',
        nameEn: '',
        sort: '0',
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const submit = () => {
        const found = problems(values, t);

        if (!SLUG.test(slug) || slug.length > 80) {
            found.slug = t('admin_cms.topics.slug_error');
        }

        setErrors(found);

        if (Object.keys(found).length > 0) {
            return;
        }

        router.post(
            createUrl,
            {
                slug,
                nameBn: values.nameBn.trim(),
                nameEn: values.nameEn.trim(),
                sort: Number(values.sort),
            },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: (sent) => setErrors(sent as Record<string, string>),
                onSuccess: onClose,
            },
        );
    };

    return (
        <TopicForm onSubmit={submit}>
            {errors.topic ? (
                <Alert tone="danger" title={errors.topic} announce />
            ) : null}
            <FormField
                label={t('admin_cms.column.slug')}
                hint={t('admin_cms.topics.slug_hint')}
                error={errors.slug}
                required
            >
                {(control) => (
                    <TextInput
                        {...control}
                        maxLength={80}
                        autoComplete="off"
                        value={slug}
                        onChange={(event) => setSlug(event.target.value)}
                    />
                )}
            </FormField>
            <TopicFields
                values={values}
                errors={errors}
                onChange={(change) =>
                    setValues((current) => ({ ...current, ...change }))
                }
            />
            <Button type="submit" loading={busy} className="self-start">
                {t('admin_cms.topics.create')}
            </Button>
        </TopicForm>
    );
}

function EditTopicForm({
    topic,
    onClose,
}: {
    topic: CmsTopicRow;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const [values, setValues] = useState<Names>({
        nameBn: topic.nameBn,
        nameEn: topic.nameEn,
        sort: String(topic.sort),
    });
    const [isActive, setIsActive] = useState(topic.isActive);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const submit = () => {
        const found = problems(values, t);
        setErrors(found);

        if (Object.keys(found).length > 0) {
            return;
        }

        router.visit(topic.updateUrl, {
            method: 'patch',
            data: {
                nameBn: values.nameBn.trim(),
                nameEn: values.nameEn.trim(),
                sort: Number(values.sort),
                isActive,
                version: topic.version,
            },
            preserveScroll: true,
            preserveState: keepUnlessStale,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onError: (sent) => setErrors(sent as Record<string, string>),
            onSuccess: onClose,
        });
    };

    return (
        <TopicForm onSubmit={submit}>
            <TopicFields
                values={values}
                errors={errors}
                onChange={(change) =>
                    setValues((current) => ({ ...current, ...change }))
                }
            />
            <Checkbox
                label={t('admin_cms.topics.active')}
                hint={t('admin_cms.topics.active_hint')}
                error={errors.isActive}
                checked={isActive}
                onCheckedChange={(checked) => setIsActive(checked === true)}
            />
            <p className="text-small text-text-secondary">
                {t('admin_cms.topics.slug_fixed', { slug: `/${topic.slug}` })}
            </p>
            <Button type="submit" loading={busy} className="self-start">
                {t('admin_cms.topics.save')}
            </Button>
        </TopicForm>
    );
}

export default function CmsTopics({ topics, actions }: CmsTopicsPageProps) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const { props } = usePage();
    const stale = (props.errors as Record<string, string> | undefined)
        ?.stale_write;
    const { run, dialog } = useAdminRun();
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<CmsTopicRow | null>(null);
    const [deleting, setDeleting] = useState<CmsTopicRow | null>(null);
    const [deleteError, setDeleteError] = useState<string>();
    const [busy, setBusy] = useState(false);
    const title = t('admin_cms.topics.title');

    const nameOf = (topic: CmsTopicRow) =>
        locale === 'bn' ? topic.nameBn : topic.nameEn;

    const columns: Column<CmsTopicRow>[] = [
        {
            key: 'name',
            header: t('admin_cms.topics.column.name'),
            cell: (row) => (
                <span className="flex flex-col">
                    <span className="text-body-strong text-text-primary">
                        {nameOf(row)}
                    </span>
                    <span
                        lang={locale === 'bn' ? 'en' : 'bn'}
                        className="text-small font-normal text-text-secondary"
                    >
                        {locale === 'bn' ? row.nameEn : row.nameBn}
                    </span>
                </span>
            ),
            priority: 1,
        },
        {
            key: 'slug',
            header: t('admin_cms.column.slug'),
            cell: (row) => (
                <span className="text-mono break-all text-text-secondary">
                    /{row.slug}
                </span>
            ),
            priority: 3,
        },
        {
            key: 'state',
            header: t('admin_cms.topics.column.state'),
            cell: (row) => (
                <Badge tone={row.isActive ? 'success' : 'neutral'}>
                    {t(
                        row.isActive
                            ? 'admin_cms.topics.on'
                            : 'admin_cms.topics.off',
                    )}
                </Badge>
            ),
            priority: 2,
        },
        {
            key: 'sort',
            header: t('admin_cms.topics.sort'),
            cell: (row) => format.number(row.sort),
            align: 'end',
            priority: 4,
        },
        {
            key: 'posts',
            header: t('admin_cms.topics.column.posts'),
            cell: (row) => format.number(row.posts),
            align: 'end',
            priority: 5,
        },
        {
            key: 'actions',
            header: t('admin_cms.topics.column.actions'),
            align: 'end',
            cell: (row) => (
                <span className="flex justify-start gap-2 md:justify-end">
                    <Button
                        size="sm"
                        variant="ghost"
                        icon={Pencil}
                        aria-label={t('admin_cms.topics.edit_button', {
                            name: nameOf(row),
                        })}
                        onClick={() => setEditing(row)}
                    />
                    {row.posts === 0 ? (
                        <Button
                            size="sm"
                            variant="ghost"
                            icon={Trash2}
                            aria-label={t('admin_cms.topics.delete_button', {
                                name: nameOf(row),
                            })}
                            onClick={() => {
                                setDeleteError(undefined);
                                setDeleting(row);
                            }}
                        />
                    ) : null}
                </span>
            ),
            priority: 6,
        },
    ];

    return (
        <AdminPage
            title={title}
            description={t('admin_cms.topics.description')}
            actions={
                <Button icon={Plus} onClick={() => setCreating(true)}>
                    {t('admin_cms.topics.new')}
                </Button>
            }
            dialog={dialog}
        >
            {stale ? <Alert tone="danger" title={stale} announce /> : null}
            <DataTable
                prop="topics"
                data={topics}
                columns={columns}
                caption={title}
                captionHidden
                getRowId={(row) => row.id}
                empty={{
                    title: t('admin_cms.topics.empty.title'),
                    message: t('admin_cms.topics.empty.message'),
                }}
            />
            <p className="text-small text-text-secondary">
                {t('admin_cms.topics.delete_help')}
            </p>

            <Sheet
                open={creating}
                onOpenChange={setCreating}
                title={t('admin_cms.topics.new')}
                description={t('admin_cms.topics.new_description')}
            >
                {creating ? (
                    <NewTopicForm
                        createUrl={actions.create}
                        onClose={() => setCreating(false)}
                    />
                ) : null}
            </Sheet>

            <Sheet
                open={editing !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setEditing(null);
                    }
                }}
                title={t('admin_cms.topics.edit')}
                description={t('admin_cms.topics.at_once')}
            >
                {editing ? (
                    <EditTopicForm
                        key={editing.id}
                        topic={editing}
                        onClose={() => setEditing(null)}
                    />
                ) : null}
            </Sheet>

            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleting(null);
                    }
                }}
                tone="danger"
                title={t('admin_cms.topics.delete_title', {
                    name: deleting ? nameOf(deleting) : '',
                })}
                description={t('admin_cms.topics.delete_body')}
                confirmLabel={t('admin_cms.topics.delete')}
                busy={busy}
                onConfirm={() => {
                    if (!deleting) {
                        return;
                    }

                    setBusy(true);
                    setDeleteError(undefined);
                    run(
                        {
                            method: 'delete',
                            url: deleting.deleteUrl,
                            data: { version: deleting.version },
                        },
                        {
                            onSuccess: () => setDeleting(null),
                            onError: (errors) =>
                                setDeleteError(
                                    errors.topic ??
                                        errors.version ??
                                        t('admin_cms.topics.delete_failed'),
                                ),
                            onFinish: () => setBusy(false),
                        },
                    );
                }}
            >
                {deleteError ? (
                    <Alert tone="danger" title={deleteError} announce />
                ) : null}
            </ConfirmDialog>
        </AdminPage>
    );
}
