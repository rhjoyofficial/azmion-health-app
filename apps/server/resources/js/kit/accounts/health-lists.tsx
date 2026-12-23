// Allergies and conditions on a profile (plan-WP-08 decision 9). A row the patient side wrote
// (`source: 'patient'`) can be added, changed and removed here; removing asks first and says what
// happens. A row a doctor wrote or an import brought belongs to the clinical record: it is
// read-only on patient screens, with "Ask for a correction". Every URL comes from the row or the
// page; a null URL means the reader may only read. The texts are health data: they are shown and
// sent, never logged or kept anywhere else.
import { Link } from '@inertiajs/react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { isoToDisplay } from '@/kit/forms/parse';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { AllergyRow, ConditionRow } from '@/types/accounts-pages';
import { useBusy } from './account-page';
import { LimitLine } from './limit-line';

type Errors = Record<string, string | undefined>;

const severityTone: Record<AllergyRow['severity'], BadgeTone> = {
    mild: 'neutral',
    moderate: 'warning',
    severe: 'danger',
    unknown: 'neutral',
};

/** An empty box is sent as null (the server keeps "not given" as null). */
function orNull(text: string): string | null {
    const trimmed = text.trim();

    return trimmed === '' ? null : trimmed;
}

/** Who wrote a read-only row, and the way to ask for a change of it (decision 32). */
function SourceNote({
    source,
    correctionHref,
}: {
    source: 'doctor' | 'import';
    correctionHref?: string | null;
}) {
    const { t } = useI18n();

    return (
        <p className="flex flex-wrap items-center gap-x-3 gap-y-1 text-small text-text-secondary">
            <span>{t(`accounts.health.source_${source}`)}</span>
            {correctionHref ? (
                <Link
                    href={correctionHref}
                    className="inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4"
                >
                    {t('accounts.health.ask_correction')}
                </Link>
            ) : null}
        </p>
    );
}

/** The two buttons of a row the patient side wrote. */
function RowButtons({
    name,
    onEdit,
    onRemove,
}: {
    name: string;
    onEdit?: () => void;
    onRemove?: () => void;
}) {
    const { t } = useI18n();

    return (
        <div className="flex flex-wrap gap-2">
            {onEdit ? (
                <Button
                    variant="secondary"
                    size="sm"
                    icon={Pencil}
                    className="min-h-touch"
                    aria-label={t('accounts.health.change_named', { name })}
                    onClick={onEdit}
                >
                    {t('accounts.health.change')}
                </Button>
            ) : null}
            {onRemove ? (
                <Button
                    variant="ghost"
                    size="sm"
                    icon={Trash2}
                    className="min-h-touch"
                    aria-label={t('accounts.health.remove_named', { name })}
                    onClick={onRemove}
                >
                    {t('accounts.health.remove')}
                </Button>
            ) : null}
        </div>
    );
}

/**
 * Which form is open: a row's id, 'new', or null. The form of a row that is gone (someone else
 * removed it and fresh rows arrived) counts as closed, so "Add" is offered again.
 */
function useOpenForm(rows: { id: string }[]) {
    const [wanted, setWanted] = useState<string | null>(null);
    const editing =
        wanted === 'new' || rows.some((row) => row.id === wanted)
            ? wanted
            : null;

    return [editing, setWanted] as const;
}

/** The frame both lists share: the rows, the empty words, the open form, the add button, the confirm. */
function ListFrame<Row extends { id: string }>({
    label,
    emptyText,
    addLabel,
    rows,
    canAdd,
    editing,
    onAdd,
    renderRow,
    form,
    removing,
    removeName,
    removeBody,
    onRemoveClose,
    onRemoveConfirm,
    busy,
}: {
    label: string;
    emptyText: string;
    addLabel: string;
    rows: Row[];
    canAdd: boolean;
    /** The id of the row in the form, 'new' for the add form, null when no form is open. */
    editing: string | null;
    onAdd: () => void;
    renderRow: (row: Row) => ReactNode;
    form: ReactNode;
    removing: boolean;
    removeName: string;
    removeBody: string;
    onRemoveClose: () => void;
    onRemoveConfirm: () => void;
    busy: boolean;
}) {
    const { t } = useI18n();

    return (
        <div className="flex min-w-0 flex-col gap-4">
            {rows.length === 0 ? (
                <p className="text-body text-text-secondary">{emptyText}</p>
            ) : (
                <ul
                    aria-label={label}
                    className="flex flex-col divide-y divide-border-default"
                >
                    {rows.map((row) => (
                        <li
                            key={row.id}
                            className="flex min-w-0 flex-col gap-2 py-3 first:pt-0 last:pb-0"
                        >
                            {editing === row.id ? form : renderRow(row)}
                        </li>
                    ))}
                </ul>
            )}
            {editing === 'new' ? form : null}
            {canAdd && editing === null ? (
                <Button
                    variant="secondary"
                    icon={Plus}
                    className="self-start"
                    data-add=""
                    onClick={onAdd}
                >
                    {addLabel}
                </Button>
            ) : null}
            <ConfirmDialog
                open={removing}
                onOpenChange={(open) => {
                    if (!open) {
                        onRemoveClose();
                    }
                }}
                tone="danger"
                title={t('accounts.health.remove_title', { name: removeName })}
                description={removeBody}
                confirmLabel={t('accounts.health.remove')}
                busy={busy}
                onConfirm={onRemoveConfirm}
            >
                <LimitLine sending={busy} />
            </ConfirmDialog>
        </div>
    );
}

/** Save and Cancel of an open form. */
function FormButtons({
    busy,
    onCancel,
}: {
    busy: boolean;
    onCancel: () => void;
}) {
    const { t } = useI18n();

    return (
        <>
            <LimitLine sending={busy} />
            <div className="flex flex-wrap gap-2">
                <Button type="submit" loading={busy}>
                    {t('common.actions.save')}
                </Button>
                <Button variant="secondary" disabled={busy} onClick={onCancel}>
                    {t('common.actions.cancel')}
                </Button>
            </div>
        </>
    );
}

type AllergyDraft = {
    substance: string;
    genericName: string;
    reaction: string;
    severity: AllergyRow['severity'];
};

export function AllergyList({
    rows,
    addUrl,
    run,
    correctionHref,
}: {
    rows: AllergyRow[];
    /** POST { substance, generic_name, reaction, severity }; null for a reader. */
    addUrl: string | null;
    run: RunAction;
    /** GET the data rights page, for "Ask for a correction" on a doctor or import row. */
    correctionHref?: string | null;
}) {
    const { t } = useI18n();
    const serverErrors = usePageErrors();
    const { busy, send } = useBusy(run);
    const [editing, setEditing] = useOpenForm(rows);
    const [draft, setDraft] = useState<AllergyDraft>({
        substance: '',
        genericName: '',
        reaction: '',
        severity: 'unknown',
    });
    const [clientErrors, setClientErrors] = useState<Errors>({});
    const [removing, setRemoving] = useState<AllergyRow | null>(null);
    const errors = { ...serverErrors, ...clientErrors };
    const severities: AllergyRow['severity'][] = [
        'mild',
        'moderate',
        'severe',
        'unknown',
    ];

    const open = (row: AllergyRow | null) => {
        setClientErrors({});
        setDraft({
            substance: row?.substance ?? '',
            genericName: row?.genericName ?? '',
            reaction: row?.reaction ?? '',
            severity: row?.severity ?? 'unknown',
        });
        setEditing(row?.id ?? 'new');
    };

    const save = () => {
        if (draft.substance.trim() === '') {
            setClientErrors({
                substance: t('accounts.health.allergy.substance_required'),
            });

            return;
        }

        setClientErrors({});

        const row = rows.find((item) => item.id === editing);
        const url = row ? row.updateUrl : addUrl;

        if (!url) {
            return;
        }

        send(
            {
                method: row ? 'put' : 'post',
                url,
                data: {
                    substance: draft.substance.trim(),
                    generic_name: orNull(draft.genericName),
                    reaction: orNull(draft.reaction),
                    severity: draft.severity,
                },
            },
            { onSuccess: () => setEditing(null) },
        );
    };

    const form = (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                save();
            }}
        >
            <FormField
                id="substance"
                label={t('accounts.health.allergy.substance')}
                hint={t('accounts.health.allergy.substance_hint')}
                error={errors.substance}
                required
            >
                {(control) => (
                    <TextInput
                        {...control}
                        maxLength={100}
                        value={draft.substance}
                        onChange={(event) =>
                            setDraft({
                                ...draft,
                                substance: event.target.value,
                            })
                        }
                    />
                )}
            </FormField>
            <FormField
                id="generic_name"
                label={t('accounts.health.allergy.generic_name')}
                error={errors.generic_name}
                optional
            >
                {(control) => (
                    <TextInput
                        {...control}
                        maxLength={100}
                        value={draft.genericName}
                        onChange={(event) =>
                            setDraft({
                                ...draft,
                                genericName: event.target.value,
                            })
                        }
                    />
                )}
            </FormField>
            <FormField
                id="reaction"
                label={t('accounts.health.allergy.reaction')}
                error={errors.reaction}
                optional
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={2}
                        maxLength={500}
                        value={draft.reaction}
                        onChange={(event) =>
                            setDraft({ ...draft, reaction: event.target.value })
                        }
                    />
                )}
            </FormField>
            <FormField
                id="severity"
                label={t('accounts.health.allergy.severity')}
                error={errors.severity}
                required
            >
                {(control) => (
                    <Select
                        {...control}
                        placeholder={false}
                        value={draft.severity}
                        onChange={(event) =>
                            setDraft({
                                ...draft,
                                severity: event.target
                                    .value as AllergyRow['severity'],
                            })
                        }
                        options={severities.map((value) => ({
                            value,
                            label: t(`accounts.health.severity.${value}`),
                        }))}
                    />
                )}
            </FormField>
            <FormButtons busy={busy} onCancel={() => setEditing(null)} />
        </form>
    );

    return (
        <ListFrame
            label={t('accounts.health.allergy.title')}
            emptyText={t('accounts.health.allergy.empty')}
            addLabel={t('accounts.health.allergy.add')}
            rows={rows}
            canAdd={addUrl !== null}
            editing={editing}
            onAdd={() => open(null)}
            form={form}
            renderRow={(row) => (
                <>
                    <div className="flex flex-wrap items-start justify-between gap-2">
                        <p className="min-w-0 text-body-strong break-words text-text-primary">
                            {row.substance}
                        </p>
                        <Badge tone={severityTone[row.severity]}>
                            {t(`accounts.health.severity.${row.severity}`)}
                        </Badge>
                    </div>
                    {row.genericName ? (
                        <p className="text-body break-words text-text-secondary">
                            {row.genericName}
                        </p>
                    ) : null}
                    {row.reaction ? (
                        <p className="text-body break-words text-text-primary">
                            {row.reaction}
                        </p>
                    ) : null}
                    {row.source === 'patient' ? (
                        <RowButtons
                            name={row.substance}
                            onEdit={row.updateUrl ? () => open(row) : undefined}
                            onRemove={
                                row.removeUrl
                                    ? () => setRemoving(row)
                                    : undefined
                            }
                        />
                    ) : (
                        <SourceNote
                            source={row.source}
                            correctionHref={correctionHref}
                        />
                    )}
                </>
            )}
            removing={removing !== null}
            removeName={removing?.substance ?? ''}
            removeBody={t('accounts.health.remove_body')}
            onRemoveClose={() => setRemoving(null)}
            onRemoveConfirm={() => {
                if (removing?.removeUrl) {
                    send(
                        { method: 'delete', url: removing.removeUrl },
                        // A used-up limit is none of these: the dialog stays, with its line.
                        {
                            onSuccess: () => setRemoving(null),
                            onError: () => setRemoving(null),
                            onDeferred: () => setRemoving(null),
                        },
                    );
                }
            }}
            busy={busy}
        />
    );
}

type ConditionDraft = {
    condition: string;
    onset: FieldResult<string>;
    status: ConditionRow['status'];
};

export function ConditionList({
    rows,
    addUrl,
    run,
    correctionHref,
}: {
    rows: ConditionRow[];
    /** POST { condition, onset_date, status }; null for a reader. */
    addUrl: string | null;
    run: RunAction;
    correctionHref?: string | null;
}) {
    const { t, digits } = useI18n();
    const serverErrors = usePageErrors();
    const { busy, send } = useBusy(run);
    const [editing, setEditing] = useOpenForm(rows);
    const [draft, setDraft] = useState<ConditionDraft>({
        condition: '',
        onset: { value: null, text: '' },
        status: 'unknown',
    });
    const [clientErrors, setClientErrors] = useState<Errors>({});
    const [removing, setRemoving] = useState<ConditionRow | null>(null);
    const errors = { ...serverErrors, ...clientErrors };
    const statuses: ConditionRow['status'][] = [
        'active',
        'resolved',
        'unknown',
    ];

    const open = (row: ConditionRow | null) => {
        setClientErrors({});
        setDraft({
            condition: row?.condition ?? '',
            onset: row?.onsetDate
                ? { value: row.onsetDate, text: isoToDisplay(row.onsetDate) }
                : { value: null, text: '' },
            status: row?.status ?? 'unknown',
        });
        setEditing(row?.id ?? 'new');
    };

    const save = () => {
        const found: Errors = {};

        if (draft.condition.trim() === '') {
            found.condition = t('accounts.health.condition.text_required');
        }

        // A date that cannot be read is said so by the date box itself.
        if (draft.onset.value === null && draft.onset.error) {
            found.onset_date = draft.onset.error;
        }

        setClientErrors(found);

        const row = rows.find((item) => item.id === editing);
        const url = row ? row.updateUrl : addUrl;

        if (Object.keys(found).length > 0 || !url) {
            return;
        }

        send(
            {
                method: row ? 'put' : 'post',
                url,
                data: {
                    condition: draft.condition.trim(),
                    onset_date: draft.onset.value
                        ? isoToDisplay(draft.onset.value)
                        : null,
                    status: draft.status,
                },
            },
            { onSuccess: () => setEditing(null) },
        );
    };

    const form = (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                save();
            }}
        >
            <FormField
                id="condition"
                label={t('accounts.health.condition.text')}
                hint={t('accounts.health.condition.text_hint')}
                error={errors.condition}
                required
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={2}
                        maxLength={500}
                        value={draft.condition}
                        onChange={(event) =>
                            setDraft({
                                ...draft,
                                condition: event.target.value,
                            })
                        }
                    />
                )}
            </FormField>
            <FormField
                id="onset_date"
                label={t('accounts.health.condition.onset')}
                hint={t('accounts.person.birth_hint')}
                error={errors.onset_date}
                optional
            >
                {(control) => (
                    <DateInput
                        {...control}
                        // A new form for another row starts from that row's date.
                        key={editing}
                        defaultValue={draft.onset.value}
                        onValueChange={(onset) => setDraft({ ...draft, onset })}
                    />
                )}
            </FormField>
            <FormField
                id="status"
                label={t('accounts.health.condition.status')}
                error={errors.status}
                required
            >
                {(control) => (
                    <Select
                        {...control}
                        placeholder={false}
                        value={draft.status}
                        onChange={(event) =>
                            setDraft({
                                ...draft,
                                status: event.target
                                    .value as ConditionRow['status'],
                            })
                        }
                        options={statuses.map((value) => ({
                            value,
                            label: t(`accounts.health.status.${value}`),
                        }))}
                    />
                )}
            </FormField>
            <FormButtons busy={busy} onCancel={() => setEditing(null)} />
        </form>
    );

    return (
        <ListFrame
            label={t('accounts.health.condition.title')}
            emptyText={t('accounts.health.condition.empty')}
            addLabel={t('accounts.health.condition.add')}
            rows={rows}
            canAdd={addUrl !== null}
            editing={editing}
            onAdd={() => open(null)}
            form={form}
            renderRow={(row) => (
                <>
                    <div className="flex flex-wrap items-start justify-between gap-2">
                        <p className="min-w-0 text-body-strong break-words text-text-primary">
                            {row.condition}
                        </p>
                        <Badge
                            tone={row.status === 'active' ? 'info' : 'neutral'}
                        >
                            {t(`accounts.health.status.${row.status}`)}
                        </Badge>
                    </div>
                    {row.onsetDate ? (
                        <p className="text-body text-text-secondary">
                            {t('accounts.health.condition.since', {
                                date: applyDigits(
                                    isoToDisplay(row.onsetDate),
                                    digits,
                                ),
                            })}
                        </p>
                    ) : null}
                    {row.source === 'patient' ? (
                        <RowButtons
                            name={row.condition}
                            onEdit={row.updateUrl ? () => open(row) : undefined}
                            onRemove={
                                row.removeUrl
                                    ? () => setRemoving(row)
                                    : undefined
                            }
                        />
                    ) : (
                        <SourceNote
                            source={row.source}
                            correctionHref={correctionHref}
                        />
                    )}
                </>
            )}
            removing={removing !== null}
            removeName={removing?.condition ?? ''}
            removeBody={t('accounts.health.remove_body')}
            onRemoveClose={() => setRemoving(null)}
            onRemoveConfirm={() => {
                if (removing?.removeUrl) {
                    send(
                        { method: 'delete', url: removing.removeUrl },
                        // A used-up limit is none of these: the dialog stays, with its line.
                        {
                            onSuccess: () => setRemoving(null),
                            onError: () => setRemoving(null),
                            onDeferred: () => setRemoving(null),
                        },
                    );
                }
            }}
            busy={busy}
        />
    );
}
