// AD-18, the one work list of the office (plan-WP-15 decision 23): whom to call, what is due first on top. It says "please call" and
// never what about. A danger message is worked on its own page, and there it is asked again who may read it.
import { Link } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import { ActButton, WholeNumber } from '@/kit/support/office-parts';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { OtherErrors } from '@/kit/forms/other-errors';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { SupportTaskRow, SupportTasksPage } from '@/types/support-pages';
import { TaskState } from './parts';

const KINDS = [
    'care_call',
    'call_back',
    'critical_alert',
    'danger_message',
    'undelivered',
    'locked_out',
    'refund_follow_up',
    'data_request_follow_up',
] as const;

const MOST_NOTE = 500;

const linkClass =
    'inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4';

const isOpenTask = ({ state }: SupportTaskRow) =>
    state === 'open' || state === 'in_progress';

export default function SupportTasks({ list, tasksUrl }: SupportTasksPage) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [ending, setEnding] = useState<SupportTaskRow | null>(null);

    const columns: Column<SupportTaskRow>[] = [
        {
            key: 'task',
            header: t('support_office.column.task'),
            priority: 1,
            cell: (row) => (
                <span className="flex flex-col items-start gap-1">
                    <span className="text-body-strong">
                        {t(`support_office.task.${row.kind}`)}
                    </span>
                    <TaskState state={row.state} />
                </span>
            ),
        },
        {
            key: 'due',
            header: t('support_office.column.due'),
            priority: 2,
            cell: (row) => (
                <span className="flex flex-col items-start gap-1">
                    {format.dateTime(row.dueAt)}
                    {row.isLate ? (
                        <Badge tone="danger" icon={TriangleAlert}>
                            {t('support_office.late')}
                        </Badge>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'contact',
            header: t('support_office.column.contact'),
            priority: 3,
            ownLine: true,
            cell: (row) => (
                <span className="flex flex-col items-start">
                    <span className="break-words">
                        {row.name ?? t('support_office.no_contact')}
                    </span>
                    {row.phone === null ? null : (
                        <WholeNumber
                            key={row.id}
                            masked={row.phone}
                            url={`${tasksUrl}/${row.id}/number`}
                        />
                    )}
                </span>
            ),
        },
        {
            key: 'handled_by',
            header: t('support_office.column.handled_by'),
            priority: 4,
            cell: (row) => (
                <span className="flex flex-col items-start gap-1">
                    {row.endedBy ?? row.handledBy ?? t('support_office.nobody')}
                    {row.tries === 0 ? null : (
                        <span className="text-small text-text-secondary">
                            {t('support_office.tries', { count: row.tries })}
                        </span>
                    )}
                    {row.note === null ? null : (
                        <span className="text-small break-words whitespace-pre-line text-text-secondary">
                            {row.note}
                        </span>
                    )}
                </span>
            ),
        },
        {
            key: 'actions',
            header: t('support_office.column.actions'),
            priority: 5,
            cell: (row) => (
                <span className="flex flex-col items-start gap-2">
                    {row.caseUrl === null ? null : (
                        <Link href={row.caseUrl} className={linkClass}>
                            {t('support_office.open_case')}
                        </Link>
                    )}
                    {row.bookingUrl === null ? null : (
                        <Link href={row.bookingUrl} className={linkClass}>
                            {t('support_office.open_booking')}
                        </Link>
                    )}
                    {/* It ends with "I have seen it" on the page of the message. */}
                    {row.isOwnSide && isOpenTask(row) ? (
                        <span className="text-small text-text-secondary">
                            {row.isNobodyElse
                                ? t('support_office.nobody_else')
                                : t('support_office.colleague_does')}
                        </span>
                    ) : null}
                    {!isOpenTask(row) ||
                    (row.isOwnSide && !row.isNobodyElse) ||
                    row.kind === 'danger_message' ? null : (
                        <>
                            {row.isMine ? null : (
                                <ActButton
                                    url={`${tasksUrl}/${row.id}/take`}
                                    label={t('support_office.take')}
                                    run={run}
                                    onRefused={setErrors}
                                />
                            )}
                            <Button
                                className="h-auto min-h-touch max-w-full py-2 text-center whitespace-normal"
                                onClick={() => setEnding(row)}
                            >
                                {t('support_office.outcome')}
                            </Button>
                        </>
                    )}
                </span>
            ),
        },
    ];
    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'state',
            label: t('support_office.filter.state'),
            options: (['open', 'unreachable', 'done'] as const).map(
                (value) => ({
                    value,
                    label: t(`support_office.task_state.${value}`),
                }),
            ),
        },
        {
            kind: 'select',
            name: 'kind',
            label: t('support_office.filter.kind'),
            options: KINDS.map((value) => ({
                value,
                label: t(`support_office.task.${value}`),
            })),
        },
        {
            kind: 'select',
            name: 'mine',
            label: t('support_office.filter.mine'),
            options: [
                { value: '1', label: t('support_office.filter.mine_yes') },
            ],
        },
    ];

    return (
        <AdminPage
            title={t('support_office.tasks.title')}
            description={t('support_office.tasks.description')}
            activeKey="support-tasks"
            dialog={dialog}
        >
            <OtherErrors errors={errors} fields={[]} />
            <AdminCard>
                <DataTable
                    prop="list"
                    data={list}
                    columns={columns}
                    filters={filters}
                    caption={t('support_office.tasks.title')}
                    captionHidden
                    getRowId={(row) => row.id}
                    empty={{
                        title: t('support_office.tasks.empty.title'),
                        message: t('support_office.tasks.empty.message'),
                    }}
                />
            </AdminCard>
            {ending === null ? null : (
                <Outcome
                    key={ending.id}
                    url={`${tasksUrl}/${ending.id}/outcome`}
                    run={run}
                    onClose={() => setEnding(null)}
                />
            )}
        </AdminPage>
    );
}

/** Reached or not, and always a word about it. A refusal stays in the window, with what was typed. */
function Outcome({
    url,
    run,
    onClose,
}: {
    url: string;
    run: ReturnType<typeof useAdminRun>['run'];
    onClose: () => void;
}) {
    const { t } = useI18n();
    const [reached, setReached] = useState<'yes' | 'no' | null>(null);
    const [note, setNote] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    return (
        <ConfirmDialog
            open
            onOpenChange={(isOpen) => {
                if (!isOpen) {
                    onClose();
                }
            }}
            title={t('support_office.outcome.title')}
            confirmLabel={t('support_office.outcome.save')}
            busy={busy}
            onConfirm={() => {
                const missing = {
                    ...(reached === null
                        ? { reached: t('forms.required') }
                        : {}),
                    ...(note.trim() === ''
                        ? { note: t('forms.required') }
                        : {}),
                };
                setErrors(missing);

                if (Object.keys(missing).length > 0) {
                    return;
                }

                setBusy(true);
                run(
                    {
                        method: 'post',
                        url,
                        data: { reached: reached === 'yes', note: note.trim() },
                    },
                    {
                        onSuccess: onClose,
                        onError: (found) =>
                            setErrors(found as Record<string, string>),
                        onFinish: () => setBusy(false),
                    },
                );
            }}
        >
            <div className="flex w-full flex-col gap-4 text-left">
                <FieldError>{errors.form}</FieldError>
                <RadioGroup
                    label={t('support_office.outcome.title')}
                    value={reached}
                    error={errors.reached}
                    required
                    disabled={busy}
                    options={[
                        {
                            value: 'yes',
                            label: t('support_office.outcome.reached'),
                        },
                        {
                            value: 'no',
                            label: t('support_office.outcome.not_reached'),
                            hint: t('support_office.outcome.not_reached_hint'),
                        },
                    ]}
                    onChange={setReached}
                />
                <FormField
                    label={t('support_office.outcome.note')}
                    hint={t('support_office.outcome.note_hint')}
                    error={errors.note}
                    required
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={3}
                            maxLength={MOST_NOTE}
                            value={note}
                            disabled={busy}
                            onChange={(event) => setNote(event.target.value)}
                        />
                    )}
                </FormField>
            </div>
        </ConfirmDialog>
    );
}
