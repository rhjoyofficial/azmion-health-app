// One editor for the five rule kinds (plan-WP-09 decisions 12 to 21; spec/06 AD-25, AD-26, AD-27,
// AD-35). The version header (status, sample badge, people, change note, the reason it was sent
// back), the entries, and the actions the page got: in a draft add, edit, remove and move entries,
// import a CSV that replaces the draft's entries (decision 20), submit for review; in review send
// back with a reason and publish (a fresh step-up, decision 13, through useAdminRun); always
// compare with the version in use and open the history. Every URL comes from the props; a null
// action is a button that is not shown. Server refusals come back as page errors (group C,
// departure C-11): values.<column> on the entry form, file and line.<n> for an import, set and
// publish for the version.
import { Link, router, usePage } from '@inertiajs/react';
import { FileUp, History, Plus, Send } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/kit/actions/button';
import { isPageMeta } from '@/kit/data/list-query';
import { Badge } from '@/kit/display/badge';
import { StatusBadge } from '@/kit/display/status-badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Sheet } from '@/kit/feedback/sheet';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Icon } from '@/kit/icons/icon';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    RuleEntryColumn,
    RuleEntryRow,
    RuleSetPageProps,
} from '@/types/admin-pages';
import { EntryTable, entryName } from './entry-table';
import type { MoveDirection } from './entry-table';
import { ImportErrors } from './import-errors';
import { bilingual, statusMap } from './rule-words';

type Cell = string | number | boolean | null;
type FormValues = Record<string, string | boolean>;

const REASON = { minLength: 1, maxLength: 500 };

function formValues(
    columns: RuleEntryColumn[],
    row: RuleEntryRow | null,
): FormValues {
    return Object.fromEntries(
        columns.map((column) => {
            const value = row?.values[column.key] ?? null;

            if (column.type === 'bool') {
                return [column.key, value === true];
            }

            return [column.key, value === null ? '' : String(value)];
        }),
    );
}

/** The cells as the server reads them: '' is null, a number field a number, a bool a bool. */
function cellValues(
    columns: RuleEntryColumn[],
    values: FormValues,
): Record<string, Cell> {
    return Object.fromEntries(
        columns.map((column) => {
            const value = values[column.key];

            if (column.type === 'bool') {
                return [column.key, value === true];
            }

            const text = typeof value === 'string' ? value : '';

            if (text.trim() === '') {
                return [column.key, null];
            }

            if (column.type === 'number') {
                const number = Number(text);

                return [column.key, Number.isFinite(number) ? number : text];
            }

            return [column.key, text];
        }),
    );
}

const fileInputClass =
    'block w-full rounded-md border border-border-strong bg-surface-card p-2 text-body text-text-primary file:mr-3 file:rounded-md file:border-0 file:bg-surface-sunken file:px-3 file:py-2 file:text-label file:text-text-primary';

function EntryForm({
    open,
    onOpenChange,
    columns,
    row,
    errors,
    busy,
    onSave,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    columns: RuleEntryColumn[];
    row: RuleEntryRow | null;
    errors: Record<string, string>;
    busy: boolean;
    onSave: (values: Record<string, Cell>) => void;
}) {
    const { t, locale } = useI18n();
    const [values, setValues] = useState<FormValues>(() =>
        formValues(columns, row),
    );
    const [shownFor, setShownFor] = useState<string | null>(row?.id ?? null);
    const [wasOpen, setWasOpen] = useState(open);

    // A new row or a fresh open starts from that row's values (adjusting state during render).
    if (open !== wasOpen || (row?.id ?? null) !== shownFor) {
        setWasOpen(open);
        setShownFor(row?.id ?? null);
        setValues(formValues(columns, row));
    }

    const set = (key: string, value: string | boolean) =>
        setValues((current) => ({ ...current, [key]: value }));
    const formId = 'rule-entry-form';
    const title = row
        ? t('admin_rules.entry.edit_title')
        : t('admin_rules.entry.add');

    return (
        <Sheet
            open={open}
            onOpenChange={onOpenChange}
            title={title}
            footer={
                <div className="flex flex-col gap-2">
                    <Button type="submit" form={formId} block loading={busy}>
                        {t('admin_rules.entry.save')}
                    </Button>
                    <Button
                        variant="ghost"
                        block
                        onClick={() => onOpenChange(false)}
                    >
                        {t('common.actions.cancel')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                noValidate
                className="flex flex-col gap-4 px-4"
                onSubmit={(event: FormEvent) => {
                    event.preventDefault();
                    onSave(cellValues(columns, values));
                }}
            >
                {columns.map((column) => {
                    const label = bilingual(column.label, locale);
                    const error = errors[`values.${column.key}`];
                    const value = values[column.key];

                    if (column.type === 'bool') {
                        return (
                            <Checkbox
                                key={column.key}
                                label={label}
                                error={error}
                                checked={value === true}
                                onCheckedChange={(checked) =>
                                    set(column.key, checked === true)
                                }
                            />
                        );
                    }

                    return (
                        <FormField key={column.key} label={label} error={error}>
                            {(control) =>
                                column.type === 'enum' ? (
                                    <Select
                                        {...control}
                                        value={
                                            typeof value === 'string'
                                                ? value
                                                : ''
                                        }
                                        onChange={(event) =>
                                            set(column.key, event.target.value)
                                        }
                                        options={(column.allowed ?? []).map(
                                            (option) => ({
                                                value: option,
                                                label: option,
                                            }),
                                        )}
                                    />
                                ) : (
                                    <TextInput
                                        {...control}
                                        inputMode={
                                            column.type === 'number'
                                                ? 'decimal'
                                                : undefined
                                        }
                                        value={
                                            typeof value === 'string'
                                                ? value
                                                : ''
                                        }
                                        onChange={(event) =>
                                            set(column.key, event.target.value)
                                        }
                                    />
                                )
                            }
                        </FormField>
                    );
                })}
            </form>
        </Sheet>
    );
}

type Dialog = 'submit' | 'sendBack' | 'publish' | 'replace' | null;

export function RuleSetEditor(props: RuleSetPageProps) {
    const { set, columns, entries, filters, write, actions } = props;
    const { t } = useI18n();
    const format = useFormat();
    const { props: page } = usePage();
    const errors = ((page as { errors?: Record<string, string> }).errors ??
        {}) as Record<string, string>;
    const { run, dialog } = useAdminRun();
    const [busy, setBusy] = useState(false);
    const [open, setOpen] = useState<Dialog>(null);
    const [form, setForm] = useState<{ row: RuleEntryRow | null } | null>(null);
    const [removing, setRemoving] = useState<RuleEntryRow | null>(null);
    const [file, setFile] = useState<File | null>(null);
    const [fileKey, setFileKey] = useState(0);

    const rows = entries?.data ?? [];
    const total =
        entries && isPageMeta(entries.meta) ? entries.meta.total : rows.length;
    const allShown =
        entries !== undefined && total === rows.length && !filters.q;
    const reorderable = actions.reorder !== null && allShown;
    const statuses = statusMap(t);

    const visitOptions = (onDone?: () => void) => ({
        preserveScroll: true,
        preserveState: true,
        onStart: () => setBusy(true),
        onFinish: () => setBusy(false),
        onSuccess: () => onDone?.(),
    });

    const saveEntry = (values: Record<string, Cell>) => {
        const row = form?.row ?? null;
        const close = () => setForm(null);

        if (row?.updateUrl) {
            router.visit(row.updateUrl, {
                ...visitOptions(close),
                method: 'patch',
                data: { values },
            });
        } else if (actions.addEntry) {
            router.post(actions.addEntry, { values }, visitOptions(close));
        }
    };

    const move = (row: RuleEntryRow, direction: MoveDirection) => {
        if (!actions.reorder) {
            return;
        }

        const ids = rows.map((item) => item.id);
        const from = ids.indexOf(row.id);
        const to = direction === 'up' ? from - 1 : from + 1;

        if (from < 0 || to < 0 || to >= ids.length) {
            return;
        }

        [ids[from], ids[to]] = [ids[to]!, ids[from]!];
        router.post(actions.reorder, { ids }, visitOptions());
    };

    const sendImport = (confirmReplace: boolean) => {
        if (!actions.import || !file) {
            return;
        }

        router.post(
            actions.import,
            { file, confirmReplace },
            {
                ...visitOptions(() => {
                    setOpen(null);
                    setFile(null);
                    setFileKey((key) => key + 1);
                }),
                forceFormData: true,
            },
        );
    };

    const startImport = () => {
        if (total > 0) {
            setOpen('replace');
        } else {
            sendImport(false);
        }
    };

    const review = (url: string | null, data: Record<string, unknown> = {}) => {
        if (!url) {
            return;
        }

        setBusy(true);
        run(
            { method: 'post', url, data },
            {
                onSuccess: () => setOpen(null),
                onDeferred: () => setOpen(null),
                onFinish: () => setBusy(false),
            },
        );
    };

    const stepUpNote = write.stepUp ? (
        <p className="text-small text-text-secondary">
            {t('admin_common.step_up.note')}
        </p>
    ) : null;

    return (
        <div className="flex flex-col gap-6">
            {set.sampleMode ? (
                <Alert tone="warning" title={t('admin_rules.sample.title')}>
                    {t('admin_rules.sample.body')}
                </Alert>
            ) : null}
            {errors.set ? (
                <Alert tone="danger" title={errors.set} announce />
            ) : null}
            {errors.publish ? (
                <Alert tone="danger" title={errors.publish} announce />
            ) : null}
            {set.sendBackReason ? (
                <Alert tone="info" title={t('admin_rules.set.sent_back')}>
                    {set.sendBackReason}
                </Alert>
            ) : null}

            <AdminCard
                title={set.title}
                actions={
                    <>
                        <StatusBadge status={set.status} map={statuses} />
                        {set.sampleMode ? (
                            <Badge tone="sample">
                                {t('admin_rules.sample.badge')}
                            </Badge>
                        ) : null}
                    </>
                }
            >
                <dl className="grid gap-x-6 gap-y-2 sm:grid-cols-[max-content_1fr]">
                    <dt className="text-label text-text-secondary">
                        {t('admin_rules.versions.column.author')}
                    </dt>
                    <dd className="text-body text-text-primary">
                        {set.author}
                    </dd>
                    <dt className="text-label text-text-secondary">
                        {t('admin_rules.versions.column.publisher')}
                    </dt>
                    <dd className="text-body text-text-primary">
                        {set.publisher ?? t('admin_common.none')}
                    </dd>
                    <dt className="text-label text-text-secondary">
                        {t('admin_rules.versions.column.published_at')}
                    </dt>
                    <dd className="text-body text-text-primary">
                        {set.publishedAt
                            ? format.date(set.publishedAt)
                            : t('admin_common.none')}
                    </dd>
                    <dt className="text-label text-text-secondary">
                        {t('admin_rules.draft.note_label')}
                    </dt>
                    <dd className="text-body whitespace-pre-line text-text-primary">
                        {set.changeNote}
                    </dd>
                </dl>
                <div className="flex flex-wrap items-center gap-3">
                    {actions.submit ? (
                        <Button icon={Send} onClick={() => setOpen('submit')}>
                            {t('admin_rules.review.submit')}
                        </Button>
                    ) : null}
                    {actions.sendBack ? (
                        <Button
                            variant="secondary"
                            onClick={() => setOpen('sendBack')}
                        >
                            {t('admin_rules.review.send_back')}
                        </Button>
                    ) : null}
                    {actions.publish ? (
                        <Button onClick={() => setOpen('publish')}>
                            {t('admin_rules.review.publish')}
                        </Button>
                    ) : null}
                    <Link
                        href={actions.diff}
                        className="inline-flex min-h-touch items-center text-label text-text-link underline-offset-4 hover:underline"
                    >
                        {t('admin_rules.compare')}
                    </Link>
                    <Link
                        href={actions.history}
                        className="inline-flex min-h-touch items-center gap-2 text-label text-text-link underline-offset-4 hover:underline"
                    >
                        <Icon icon={History} size="sm" />
                        {t('admin_common.history')}
                    </Link>
                </div>
            </AdminCard>

            <ImportErrors errors={errors} />

            <AdminCard
                title={t('admin_rules.entries.caption')}
                actions={
                    actions.addEntry ? (
                        <Button
                            icon={Plus}
                            variant="secondary"
                            onClick={() => setForm({ row: null })}
                        >
                            {t('admin_rules.entry.add')}
                        </Button>
                    ) : null
                }
            >
                {actions.import ? (
                    <div className="flex flex-wrap items-end gap-3">
                        <FormField
                            label={t('admin_rules.import.file_label')}
                            hint={t('admin_rules.import.hint')}
                            className="min-w-0 flex-1"
                        >
                            {(control) => (
                                <input
                                    key={fileKey}
                                    {...control}
                                    type="file"
                                    accept=".csv,text/csv"
                                    className={fileInputClass}
                                    onChange={(event) =>
                                        setFile(event.target.files?.[0] ?? null)
                                    }
                                />
                            )}
                        </FormField>
                        <Button
                            icon={FileUp}
                            variant="secondary"
                            disabled={!file}
                            loading={busy && open === null && file !== null}
                            onClick={startImport}
                        >
                            {t('admin_rules.import.action')}
                        </Button>
                    </div>
                ) : null}
                {actions.reorder && !allShown ? (
                    <p className="text-small text-text-secondary">
                        {t('admin_rules.entry.reorder_hint')}
                    </p>
                ) : null}
                <EntryTable
                    columns={columns}
                    entries={entries}
                    reorderable={reorderable}
                    onEdit={(row) => setForm({ row })}
                    onDelete={setRemoving}
                    onMove={move}
                />
            </AdminCard>

            <EntryForm
                open={form !== null}
                onOpenChange={(next) => {
                    if (!next) {
                        setForm(null);
                    }
                }}
                columns={columns}
                row={form?.row ?? null}
                errors={errors}
                busy={busy}
                onSave={saveEntry}
            />

            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(next) => {
                    if (!next) {
                        setRemoving(null);
                    }
                }}
                tone="danger"
                title={t('admin_rules.entry.remove_title')}
                description={
                    removing
                        ? `${entryName(columns, removing)}. ${t('admin_rules.entry.remove_body')}`
                        : undefined
                }
                confirmLabel={t('admin_rules.entry.remove_confirm')}
                busy={busy}
                onConfirm={() => {
                    if (removing?.deleteUrl) {
                        router.visit(removing.deleteUrl, {
                            ...visitOptions(() => setRemoving(null)),
                            method: 'delete',
                        });
                    }
                }}
            />

            <ConfirmDialog
                open={open === 'replace'}
                onOpenChange={(next) => setOpen(next ? 'replace' : null)}
                title={t('admin_rules.import.replace_title')}
                description={t('admin_rules.import.replace_body', { n: total })}
                confirmLabel={t('admin_rules.import.confirm')}
                busy={busy}
                onConfirm={() => sendImport(true)}
            />

            <ConfirmDialog
                open={open === 'submit'}
                onOpenChange={(next) => setOpen(next ? 'submit' : null)}
                title={t('admin_rules.review.submit_title')}
                description={t('admin_rules.review.submit_body')}
                confirmLabel={t('admin_rules.review.submit')}
                busy={busy}
                onConfirm={() => review(actions.submit)}
            />

            <ConfirmDialog
                open={open === 'sendBack'}
                onOpenChange={(next) => setOpen(next ? 'sendBack' : null)}
                title={t('admin_rules.review.send_back_title')}
                description={t('admin_rules.review.send_back_body')}
                confirmLabel={t('admin_rules.review.send_back')}
                reasonRequired={{
                    ...REASON,
                    label: t('admin_common.reason.label'),
                }}
                busy={busy}
                onConfirm={(reason) => review(actions.sendBack, { reason })}
            />

            <ConfirmDialog
                open={open === 'publish'}
                onOpenChange={(next) => setOpen(next ? 'publish' : null)}
                title={t('admin_rules.review.publish_title', {
                    n: set.versionNo,
                })}
                description={t('admin_rules.review.publish_body')}
                confirmLabel={t('admin_rules.review.publish')}
                busy={busy}
                onConfirm={() => review(actions.publish)}
            >
                {stepUpNote}
            </ConfirmDialog>

            {dialog}
        </div>
    );
}
