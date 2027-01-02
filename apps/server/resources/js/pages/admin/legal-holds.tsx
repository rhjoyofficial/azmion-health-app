// Legal holds (plan-WP-08 decision 34, spec/03 9.1): a hold on a person stops the deletion of that
// data until it is released; it never blocks the person's own export or consent rights. Admin
// only. The form offers no hold on one consult yet: no staff page shows the id of a consult (the
// list can show such a hold). Placing a hold takes a reason of 20 characters or more; a release
// takes a reason too and says before its button works which hold it is, what it lets happen and
// that every active admin is told. When another live hold covers the same person, the row and the
// dialog say that this release does not free them. Both writes go through the step-up. The list is server-paged,
// live holds first.
import { Scale } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Sheet } from '@/kit/feedback/sheet';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors, errorWords } from '@/kit/forms/other-errors';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { LegalHoldRow, LegalHoldsPageProps } from '@/types/admin-pages';

/** The reason of a hold: 20 characters or more (the database refuses less). */
const HOLD_REASON = { min: 20, max: 500 };
/** The reason of a release: any words, as on the WP-09 pages. */
const RELEASE_REASON = { minLength: 1, maxLength: 500 };

/** An ID as the office pages show it, for copying. */
const PERSON_ID = /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;

type PlaceForm = { personId: string; reason: string };

const blank: PlaceForm = { personId: '', reason: '' };

export default function LegalHolds({ holds, actions }: LegalHoldsPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [placing, setPlacing] = useState(false);
    const [form, setForm] = useState<PlaceForm>(blank);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [releasing, setReleasing] = useState<LegalHoldRow | null>(null);
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<string | null>(null);

    // A new form every time: never the person of the one before.
    const openForm = () => {
        setForm(blank);
        setErrors({});
        setPlacing(true);
    };

    const place = () => {
        // Enter in the id box while the first hold is on its way.
        if (busy) {
            return;
        }

        const next: Record<string, string> = {};
        const reason = form.reason.trim();

        if (form.personId.trim() === '') {
            next.person_id = t('accounts.admin.holds.error.person');
        } else if (!PERSON_ID.test(form.personId.trim())) {
            next.person_id = t('accounts.admin.holds.error.person_shape');
        }

        if (reason.length < HOLD_REASON.min) {
            next.reason = t('accounts.admin.error.reason_short', {
                min: HOLD_REASON.min,
            });
        }

        setErrors(next);

        if (Object.keys(next).length > 0) {
            return;
        }

        setBusy(true);
        run(
            {
                method: 'post',
                url: actions.place,
                data: { person_id: form.personId.trim(), reason },
            },
            {
                onSuccess: () => {
                    setPlacing(false);
                    setForm(blank);
                    setErrors({});
                },
                onDeferred: () => setPlacing(false),
                onError: (failed) => {
                    // Closed for the step-up: open again, with what was typed.
                    setPlacing(true);
                    setErrors(errorWords(failed));
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const release = (reason?: string) => {
        if (releasing === null || releasing.releaseUrl === null) {
            return;
        }

        setBusy(true);
        setFailure(null);
        run(
            {
                method: 'delete',
                url: releasing.releaseUrl,
                data: { reason: reason ?? '' },
            },
            {
                onSuccess: () => setReleasing(null),
                onDeferred: () => setReleasing(null),
                onError: (failed) => {
                    setReleasing(null);
                    setFailure(
                        String(
                            Object.values(failed)[0] ??
                                t('accounts.admin.error.not_done'),
                        ),
                    );
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const columns: Column<LegalHoldRow>[] = [
        {
            key: 'subject',
            header: t('accounts.admin.holds.column.subject'),
            priority: 1,
            cell: (row) => (
                <span className="flex flex-wrap items-center gap-2">
                    {row.subject.label}
                    <Badge tone="neutral">
                        {t(`accounts.admin.holds.type.${row.subject.type}`)}
                    </Badge>
                </span>
            ),
        },
        {
            key: 'reason',
            header: t('accounts.admin.holds.column.reason'),
            priority: 2,
            cell: (row) => (
                <span className="whitespace-pre-wrap">{row.reason}</span>
            ),
        },
        {
            key: 'placed',
            header: t('accounts.admin.holds.column.placed'),
            priority: 3,
            cell: (row) =>
                t('admin_common.who_when', {
                    who: row.placedByName,
                    when: format.dateTime(row.placedAt),
                }),
        },
        {
            key: 'state',
            header: t('accounts.admin.holds.column.state'),
            priority: 4,
            cell: (row) =>
                row.releasedAt === null ? (
                    <span className="flex flex-col gap-1">
                        <Badge tone="warning" className="self-start">
                            {t('accounts.admin.holds.state.active')}
                        </Badge>
                        {row.otherHoldRemains ? (
                            <span className="text-small text-text-secondary">
                                {t('accounts.admin.holds.other_remains')}
                            </span>
                        ) : null}
                    </span>
                ) : (
                    <span className="flex flex-col gap-1">
                        <Badge tone="neutral" className="self-start">
                            {t('accounts.admin.holds.state.released')}
                        </Badge>
                        <span className="text-small text-text-secondary">
                            {t('admin_common.who_when', {
                                who:
                                    row.releasedByName ??
                                    t('admin_common.none'),
                                when: format.dateTime(row.releasedAt),
                            })}
                        </span>
                        {row.releaseReason ? (
                            <span className="text-small whitespace-pre-wrap text-text-secondary">
                                {row.releaseReason}
                            </span>
                        ) : null}
                        {row.otherHoldRemains ? (
                            <span className="text-small text-text-secondary">
                                {t(
                                    'accounts.admin.holds.other_remains_released',
                                )}
                            </span>
                        ) : null}
                    </span>
                ),
        },
        {
            key: 'action',
            header: t('accounts.admin.holds.column.action'),
            align: 'end',
            priority: 5,
            cell: (row) =>
                row.releaseUrl ? (
                    <Button
                        variant="secondary"
                        size="sm"
                        onClick={() => setReleasing(row)}
                        aria-label={t('accounts.admin.holds.release_of', {
                            name: row.subject.label,
                            reason: row.reason,
                        })}
                    >
                        {t('accounts.admin.holds.release')}
                    </Button>
                ) : null,
        },
    ];

    return (
        <AdminPage
            title={t('accounts.admin.holds.title')}
            description={t('accounts.admin.holds.description')}
            actions={
                <Button icon={Scale} onClick={openForm}>
                    {t('accounts.admin.holds.place')}
                </Button>
            }
            dialog={dialog}
        >
            {failure ? <Alert tone="danger" title={failure} announce /> : null}
            <DataTable
                prop="holds"
                data={holds}
                columns={columns}
                caption={t('accounts.admin.holds.title')}
                captionHidden
                getRowId={(row) => row.holdId}
                empty={{
                    title: t('accounts.admin.holds.empty.title'),
                    message: t('accounts.admin.holds.empty.message'),
                }}
            />
            <Sheet
                open={placing}
                onOpenChange={setPlacing}
                title={t('accounts.admin.holds.place')}
                description={t('accounts.admin.holds.place.description')}
                footer={
                    <Button loading={busy} onClick={place}>
                        {t('accounts.admin.holds.place.submit')}
                    </Button>
                }
            >
                <form
                    noValidate
                    className="flex flex-col gap-4 px-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        place();
                    }}
                >
                    <OtherErrors
                        errors={errors}
                        fields={['person_id', 'reason']}
                    />
                    <FormField
                        label={t('accounts.admin.holds.id.person')}
                        hint={t('accounts.admin.holds.person_hint')}
                        error={errors.person_id}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                autoComplete="off"
                                value={form.personId}
                                onChange={(event) =>
                                    setForm((current) => ({
                                        ...current,
                                        personId: event.target.value,
                                    }))
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('accounts.admin.holds.reason')}
                        hint={t('accounts.admin.holds.reason_hint', {
                            min: HOLD_REASON.min,
                        })}
                        error={errors.reason}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={4}
                                maxLength={HOLD_REASON.max}
                                value={form.reason}
                                onChange={(event) =>
                                    setForm((current) => ({
                                        ...current,
                                        reason: event.target.value,
                                    }))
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
                open={releasing !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setReleasing(null);
                    }
                }}
                tone="danger"
                title={t('accounts.admin.holds.release.title', {
                    name: releasing?.subject.label ?? '',
                })}
                description={t('accounts.admin.holds.release.body')}
                confirmLabel={t('accounts.admin.holds.release.confirm')}
                reasonRequired={{
                    ...RELEASE_REASON,
                    label: t('admin_common.reason.label'),
                    hint: t('admin_common.reason.hint_no_name'),
                }}
                busy={busy}
                onConfirm={release}
            >
                {releasing?.otherHoldRemains ? (
                    <Alert
                        tone="warning"
                        title={t('accounts.admin.holds.other_remains')}
                    />
                ) : null}
                {releasing ? (
                    <dl className="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1 text-body">
                        <dt className="text-text-secondary">
                            {t('accounts.admin.holds.column.subject')}
                        </dt>
                        <dd>
                            {t(
                                `accounts.admin.holds.type.${releasing.subject.type}`,
                            )}
                        </dd>
                        <dt className="text-text-secondary">
                            {t('accounts.admin.holds.column.reason')}
                        </dt>
                        <dd className="whitespace-pre-wrap">
                            {releasing.reason}
                        </dd>
                        <dt className="text-text-secondary">
                            {t('accounts.admin.holds.column.placed')}
                        </dt>
                        <dd>
                            {t('admin_common.who_when', {
                                who: releasing.placedByName,
                                when: format.dateTime(releasing.placedAt),
                            })}
                        </dd>
                    </dl>
                ) : null}
            </ConfirmDialog>
        </AdminPage>
    );
}
