// AD-23 data rights queue (plan-WP-08 decision 35): export, correction and deletion requests in a
// server-paged table sorted by the due day, with filters for status, type, overdue and "assigned to
// me"; overdue rows are marked in words. One more action for operations: open a request for a
// dependant removed longer ago than the restore window (decision 49), with a written reason of 10
// to 300 characters, sent in the body of a POST.
import { FilePlus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { RequestStatus } from '@/kit/accounts/request-status';
import type { RequestStatusCode } from '@/kit/accounts/request-status';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors, errorWords } from '@/kit/forms/other-errors';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    AdminDataRequestRow,
    DataRequestTypeCode,
    DataRequestsPageProps,
} from '@/types/admin-pages';

const REASON = { min: 10, max: 300 };

const STATUSES: RequestStatusCode[] = [
    'received',
    'in_progress',
    'waiting_patient',
    'switched_off',
    'done',
    'refused',
    'cancelled',
];

const TYPES: DataRequestTypeCode[] = ['export', 'correction', 'deletion'];

type OpenForm = { personId: string; type: string; reason: string };

const blank: OpenForm = { personId: '', type: '', reason: '' };

export default function DataRequests({
    requests,
    actions,
}: DataRequestsPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [open, setOpen] = useState(false);
    const [form, setForm] = useState<OpenForm>(blank);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const statusLabel = (status: RequestStatusCode) =>
        status === 'waiting_patient'
            ? t('accounts.data_request.status.waiting_patient.staff')
            : t(`accounts.data_request.status.${status}`);

    const columns: Column<AdminDataRequestRow>[] = [
        {
            key: 'person',
            header: t('accounts.admin.requests.column.person'),
            priority: 1,
            cell: (row) => row.personName,
        },
        {
            key: 'type',
            header: t('accounts.admin.requests.column.type'),
            priority: 2,
            cell: (row) => (
                <span className="flex flex-wrap items-center gap-2">
                    {t(`accounts.admin.requests.type.${row.type}`)}
                    {row.origin === 'request' ? null : (
                        <Badge tone="neutral">
                            {t(`accounts.admin.requests.origin.${row.origin}`)}
                        </Badge>
                    )}
                </span>
            ),
        },
        {
            key: 'status',
            header: t('accounts.admin.requests.column.status'),
            priority: 3,
            cell: (row) => (
                <RequestStatus
                    status={row.status}
                    viewer="staff"
                    overdue={row.overdue}
                />
            ),
        },
        {
            key: 'assigned',
            header: t('accounts.admin.requests.column.assigned'),
            cell: (row) =>
                row.assignedToName ?? t('accounts.admin.requests.unassigned'),
        },
        {
            key: 'asked',
            header: t('accounts.admin.requests.column.asked'),
            cell: (row) => format.date(row.createdAt),
        },
        {
            key: 'due',
            header: t('accounts.admin.requests.column.due'),
            priority: 4,
            cell: (row) => format.date(row.dueAt),
        },
    ];

    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'status',
            label: t('accounts.admin.requests.column.status'),
            options: STATUSES.map((status) => ({
                value: status,
                label: statusLabel(status),
            })),
        },
        {
            kind: 'select',
            name: 'type',
            label: t('accounts.admin.requests.column.type'),
            options: TYPES.map((type) => ({
                value: type,
                label: t(`accounts.admin.requests.type.${type}`),
            })),
        },
        {
            kind: 'chips',
            name: 'overdue',
            label: t('accounts.data_request.overdue'),
            options: [
                { value: '1', label: t('accounts.data_request.overdue') },
            ],
        },
        {
            kind: 'chips',
            name: 'mine',
            label: t('accounts.admin.requests.filter.mine'),
            options: [
                {
                    value: '1',
                    label: t('accounts.admin.requests.filter.mine'),
                },
            ],
        },
    ];

    const set = (field: keyof OpenForm, value: string) =>
        setForm((current) => ({ ...current, [field]: value }));

    // A new form every time: never the person of the one before.
    const openForm = () => {
        setForm(blank);
        setErrors({});
        setOpen(true);
    };

    const submit = () => {
        // Enter in the id box while the first request is on its way.
        if (busy) {
            return;
        }

        const next: Record<string, string> = {};
        const reason = form.reason.trim();

        if (form.personId.trim() === '') {
            next.person_id = t('accounts.admin.requests.open.error.person');
        }

        if (form.type === '') {
            next.type = t('accounts.admin.requests.open.error.type');
        }

        if (reason.length < REASON.min) {
            next.reason = t('accounts.admin.error.reason_short', {
                min: REASON.min,
            });
        }

        setErrors(next);

        if (Object.keys(next).length > 0 || actions.openForRemoved === null) {
            return;
        }

        setBusy(true);
        run(
            {
                method: 'post',
                url: actions.openForRemoved,
                data: {
                    person_id: form.personId.trim(),
                    type: form.type,
                    reason,
                },
            },
            {
                onSuccess: () => {
                    setOpen(false);
                    setForm(blank);
                    setErrors({});
                },
                onError: (failed) => setErrors(errorWords(failed)),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <AdminPage
            title={t('accounts.admin.requests.title')}
            description={t('accounts.admin.requests.description')}
            actions={
                actions.openForRemoved ? (
                    <Button
                        variant="secondary"
                        icon={FilePlus}
                        // The words are long: on a narrow screen they go on two lines.
                        className="h-auto max-w-full whitespace-normal"
                        onClick={openForm}
                    >
                        {t('accounts.admin.requests.open')}
                    </Button>
                ) : undefined
            }
            dialog={dialog}
        >
            <DataTable
                prop="requests"
                data={requests}
                columns={columns}
                filters={filters}
                caption={t('accounts.admin.requests.caption')}
                captionHidden
                getRowId={(row) => row.requestId}
                rowHref={(row) => row.url}
                empty={{
                    title: t('accounts.admin.requests.empty.title'),
                    message: t('accounts.admin.requests.empty.message'),
                }}
            />
            <Alert tone="info" title={t('accounts.admin.requests.keeps.title')}>
                {t('accounts.admin.requests.keeps.body')}
            </Alert>
            {actions.openForRemoved ? (
                <Sheet
                    open={open}
                    onOpenChange={setOpen}
                    title={t('accounts.admin.requests.open')}
                    description={t('accounts.admin.requests.open.description')}
                    footer={
                        <Button loading={busy} onClick={submit}>
                            {t('accounts.admin.requests.open.submit')}
                        </Button>
                    }
                >
                    <form
                        noValidate
                        className="flex flex-col gap-4 px-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            submit();
                        }}
                    >
                        <OtherErrors
                            errors={errors}
                            fields={['person_id', 'type', 'reason']}
                        />
                        <FormField
                            label={t('accounts.admin.requests.open.person')}
                            hint={t('accounts.admin.requests.open.person_hint')}
                            error={errors.person_id}
                            required
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    autoComplete="off"
                                    value={form.personId}
                                    onChange={(event) =>
                                        set('personId', event.target.value)
                                    }
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t('accounts.admin.requests.column.type')}
                            error={errors.type}
                            required
                        >
                            {(control) => (
                                <Select
                                    {...control}
                                    value={form.type}
                                    onChange={(event) =>
                                        set('type', event.target.value)
                                    }
                                    options={TYPES.map((type) => ({
                                        value: type,
                                        label: t(
                                            `accounts.admin.requests.type.${type}`,
                                        ),
                                    }))}
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t('accounts.admin.reason_for_opening')}
                            hint={t('accounts.admin.reason_for_opening.hint', {
                                min: REASON.min,
                            })}
                            error={errors.reason}
                            required
                        >
                            {(control) => (
                                <Textarea
                                    {...control}
                                    rows={3}
                                    maxLength={REASON.max}
                                    value={form.reason}
                                    onChange={(event) =>
                                        set('reason', event.target.value)
                                    }
                                />
                            )}
                        </FormField>
                    </form>
                </Sheet>
            ) : null}
        </AdminPage>
    );
}
