// How calls are recorded (CR-10, plan-WP-16 decision 37): a rule for a speciality, for a kind of consult, or for both. A new rule ends the
// old one of the same place, and the old one stays in the list. For a consult that is booked already only a stricter rule counts.
import { Video } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Sheet } from '@/kit/feedback/sheet';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors, errorWords } from '@/kit/forms/other-errors';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Select } from '@/kit/forms/select';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    RecordingMode,
    RecordingRuleRow,
    RecordingRulesPage,
} from '@/types/recording-pages';

const REASON = { minLength: 10, maxLength: 500 };
const MODES: RecordingMode[] = ['audio_video', 'audio_only', 'off'];

type Form = {
    speciality: string;
    kind: string;
    mode: RecordingMode | null;
    reason: string;
};

const blank: Form = { speciality: '', kind: '', mode: null, reason: '' };

export default function RecordingRules({
    rules,
    default: usual,
    specialities,
    kinds,
    actions,
}: RecordingRulesPage) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [isOpen, setIsOpen] = useState(false);
    const [form, setForm] = useState<Form>(blank);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [ending, setEnding] = useState<RecordingRuleRow | null>(null);
    const [isBusy, setIsBusy] = useState(false);
    const place = (row: RecordingRuleRow) =>
        [
            row.speciality?.[locale],
            row.kind === null ? null : t(`recording_office.kind.${row.kind}`),
        ]
            .filter(Boolean)
            .join(', ');
    const set = (part: Partial<Form>) =>
        setForm((old) => ({ ...old, ...part }));

    const save = () => {
        if (isBusy) {
            return;
        }
        const next = {
            ...(form.speciality === '' && form.kind === ''
                ? { speciality_id: t('recording_office.rules.where_missing') }
                : {}),
            ...(form.mode === null
                ? { mode: t('recording_office.rules.mode_missing') }
                : {}),
            ...(form.reason.trim().length < REASON.minLength
                ? {
                      reason: t('recording_office.reason_short', {
                          min: REASON.minLength,
                      }),
                  }
                : {}),
        };
        setErrors(next);

        if (Object.keys(next).length > 0) {
            return;
        }
        setIsBusy(true);
        run(
            {
                method: 'post',
                url: actions.set,
                data: {
                    speciality_id: form.speciality || null,
                    kind: form.kind || null,
                    mode: form.mode,
                    reason: form.reason.trim(),
                },
            },
            {
                onSuccess: () => setIsOpen(false),
                onDeferred: () => setIsOpen(false),
                onError: (failed) => {
                    // Closed for the PIN: open again, with what was typed.
                    setIsOpen(true);
                    setErrors(errorWords(failed));
                },
                onFinish: () => setIsBusy(false),
            },
        );
    };

    const end = (reason?: string) => {
        if (ending?.endUrl == null) {
            return;
        }
        setIsBusy(true);
        run(
            {
                method: 'delete',
                url: ending.endUrl,
                data: { reason: reason ?? '' },
            },
            {
                onSuccess: () => setEnding(null),
                onDeferred: () => setEnding(null),
                onError: () => setEnding(null),
                onFinish: () => setIsBusy(false),
            },
        );
    };

    const columns: Column<RecordingRuleRow>[] = [
        {
            key: 'where',
            header: t('recording_office.rules.where'),
            priority: 1,
            cell: place,
        },
        {
            key: 'mode',
            header: t('recording_office.rules.mode'),
            priority: 1,
            cell: (row) => t(`recording_office.mode.${row.mode}`),
        },
        {
            key: 'reason',
            header: t('recording_office.reason'),
            priority: 3,
            cell: (row) => (
                <span className="whitespace-pre-wrap">{row.reason}</span>
            ),
        },
        {
            key: 'set',
            header: t('recording_office.rules.set_by'),
            priority: 4,
            cell: (row) =>
                t('admin_common.who_when', {
                    who: row.setByName,
                    when: format.dateTime(row.setAt),
                }),
        },
        {
            key: 'state',
            header: t('recording_office.state'),
            align: 'end',
            priority: 2,
            cell: (row) =>
                row.endUrl === null ? (
                    <Badge tone="neutral">
                        {t('recording_office.rules.is_over')}
                    </Badge>
                ) : (
                    <Button
                        variant="secondary"
                        size="sm"
                        onClick={() => setEnding(row)}
                        aria-label={t('recording_office.rules.end_of', {
                            name: place(row),
                        })}
                    >
                        {t('recording_office.rules.end')}
                    </Button>
                ),
        },
    ];

    return (
        <AdminPage
            title={t('recording_office.rules.title')}
            description={t('recording_office.rules.description', {
                mode: t(`recording_office.mode.${usual}`),
            })}
            actions={
                <Button
                    icon={Video}
                    onClick={() => {
                        setForm(blank);
                        setErrors({});
                        setIsOpen(true);
                    }}
                >
                    {t('recording_office.rules.new')}
                </Button>
            }
            dialog={dialog}
        >
            <DataTable
                prop="rules"
                data={rules}
                columns={columns}
                caption={t('recording_office.rules.title')}
                captionHidden
                getRowId={(row) => row.ruleId}
                empty={{
                    title: t('recording_office.rules.none'),
                    message: t('recording_office.rules.none_message'),
                }}
            />
            <Sheet
                open={isOpen}
                onOpenChange={setIsOpen}
                title={t('recording_office.rules.new')}
                description={t('recording_office.rules.new_description')}
                footer={
                    <Button loading={isBusy} onClick={save}>
                        {t('recording_office.rules.save')}
                    </Button>
                }
            >
                <form
                    noValidate
                    className="flex flex-col gap-4 px-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        save();
                    }}
                >
                    <OtherErrors
                        errors={errors}
                        fields={['speciality_id', 'kind', 'mode', 'reason']}
                    />
                    <FormField
                        label={t('recording_office.rules.speciality')}
                        error={errors.speciality_id}
                    >
                        {(control) => (
                            <Select
                                {...control}
                                placeholder={false}
                                value={form.speciality}
                                onChange={(event) =>
                                    set({ speciality: event.target.value })
                                }
                                options={[
                                    {
                                        value: '',
                                        label: t('recording_office.rules.all'),
                                    },
                                    ...specialities.map((one) => ({
                                        value: one.id,
                                        label: one.name[locale],
                                    })),
                                ]}
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('recording_office.rules.kind')}
                        error={errors.kind}
                    >
                        {(control) => (
                            <Select
                                {...control}
                                placeholder={false}
                                value={form.kind}
                                onChange={(event) =>
                                    set({ kind: event.target.value })
                                }
                                options={[
                                    {
                                        value: '',
                                        label: t('recording_office.rules.all'),
                                    },
                                    ...kinds.map((kind) => ({
                                        value: kind,
                                        label: t(
                                            `recording_office.kind.${kind}`,
                                        ),
                                    })),
                                ]}
                            />
                        )}
                    </FormField>
                    <RadioGroup
                        label={t('recording_office.rules.mode')}
                        error={errors.mode}
                        value={form.mode}
                        onChange={(mode) => set({ mode })}
                        options={MODES.map((mode) => ({
                            value: mode,
                            label: t(`recording_office.mode.${mode}`),
                        }))}
                    />
                    <FormField
                        label={t('recording_office.reason')}
                        error={errors.reason}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={3}
                                maxLength={REASON.maxLength}
                                value={form.reason}
                                onChange={(event) =>
                                    set({ reason: event.target.value })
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
                open={ending !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setEnding(null);
                    }
                }}
                title={t('recording_office.rules.end_title')}
                description={ending === null ? null : place(ending)}
                confirmLabel={t('recording_office.rules.end')}
                reasonRequired={REASON}
                busy={isBusy}
                onConfirm={end}
            />
        </AdminPage>
    );
}
