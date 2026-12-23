// The one form of AD-13 for a department and for a speciality (plan-WP-11 decision 25): both names,
// the place in the list and the switch; a speciality also has its department and the mark of general
// practice. A row that is switched off needs a reason. A save from an older page is refused and the
// page starts again from the fresh values.
import { router } from '@inertiajs/react';
import { useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { keepUnlessStale } from '@/kit/data/stale-write';
import { useFeeWords } from '@/kit/fees/fee-words';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { Switch } from '@/kit/forms/switch';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import type { DepartmentRow, SpecialityRow } from '@/types/doctors-pages';

export type Entry =
    | { of: 'department'; row: DepartmentRow | null }
    | {
          of: 'speciality';
          row: SpecialityRow | null;
          /** The department a new one is made in. */
          departmentId?: string;
      };

/** Mount it to open it: the fields start from the row. */
export function EntrySheet({
    entry,
    departments,
    createUrl,
    onClose,
}: {
    entry: Entry;
    departments: DepartmentRow[];
    createUrl: string;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const { nameOf } = useFeeWords();
    const { row } = entry;
    const speciality = entry.of === 'speciality' ? entry.row : null;
    const formId = useId();
    const [nameBn, setNameBn] = useState(row?.name.bn ?? '');
    const [nameEn, setNameEn] = useState(row?.name.en ?? '');
    const [sort, setSort] = useState(String(row?.sort ?? 0));
    const [isActive, setActive] = useState(row?.isActive ?? true);
    const [isGp, setGp] = useState(speciality?.isGp ?? false);
    const [department, setDepartment] = useState(
        speciality?.departmentId ??
            (entry.of === 'speciality' ? (entry.departmentId ?? '') : ''),
    );
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const isSwitchedOff = row !== null && row.isActive && !isActive;
    // A main speciality of somebody can not be switched off: said before it is tried.
    const doctors = speciality?.primaryDoctorCount ?? 0;
    const isHeld = doctors > 0 && row?.isActive === true;

    const isReady =
        nameBn.trim().length >= 2 &&
        nameEn.trim().length >= 2 &&
        /^[0-9]{1,4}$/.test(sort) &&
        (entry.of === 'department' || department !== '') &&
        (!isSwitchedOff || reason.trim() !== '');

    const submit = () => {
        if (!isReady || busy) {
            return;
        }

        router.visit(row?.saveUrl ?? createUrl, {
            method: row ? 'patch' : 'post',
            data: {
                name_bn: nameBn.trim(),
                name_en: nameEn.trim(),
                sort: Number(sort),
                is_active: isActive,
                ...(entry.of === 'speciality'
                    ? { department_id: department, is_gp: isGp }
                    : {}),
                ...(row ? { version: row.version } : {}),
                ...(isSwitchedOff ? { reason: reason.trim() } : {}),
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
        <Sheet
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
            title={t(`fees.${entry.of}.${row ? 'edit' : 'new'}`)}
            description={t(`fees.${entry.of}.text`)}
            // Save stays in view while a long form scrolls on a phone.
            footer={
                <div className="flex flex-wrap gap-3">
                    <Button
                        type="submit"
                        form={formId}
                        loading={busy}
                        disabled={!isReady}
                    >
                        {t('common.actions.save')}
                    </Button>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.actions.cancel')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                noValidate
                className="flex flex-col gap-4 px-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    submit();
                }}
            >
                {errors.form ? (
                    <Alert tone="danger" title={errors.form} announce />
                ) : null}
                <FormField
                    label={t('fees.entry.name_bn')}
                    error={errors.name_bn}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            lang="bn"
                            maxLength={80}
                            value={nameBn}
                            onChange={(event) => setNameBn(event.target.value)}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('fees.entry.name_en')}
                    error={errors.name_en}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            lang="en"
                            maxLength={80}
                            value={nameEn}
                            onChange={(event) => setNameEn(event.target.value)}
                        />
                    )}
                </FormField>
                {entry.of === 'speciality' ? (
                    <FormField
                        label={t('fees.entry.department')}
                        error={errors.department_id}
                        required
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={department}
                                onChange={(event) =>
                                    setDepartment(event.target.value)
                                }
                                options={departments.map((item) => ({
                                    value: item.id,
                                    label: nameOf(item.name),
                                    disabled:
                                        !item.isActive &&
                                        item.id !== department,
                                }))}
                            />
                        )}
                    </FormField>
                ) : null}
                <FormField
                    label={t('fees.entry.sort')}
                    hint={t('fees.entry.sort_hint')}
                    error={errors.sort}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            inputMode="numeric"
                            maxLength={4}
                            value={sort}
                            onChange={(event) => setSort(event.target.value)}
                        />
                    )}
                </FormField>
                {entry.of === 'speciality' ? (
                    <div>
                        <Switch
                            label={t('fees.entry.gp')}
                            hint={t('fees.entry.gp_hint')}
                            checked={isGp}
                            onCheckedChange={setGp}
                        />
                        <FieldError>{errors.is_gp}</FieldError>
                    </div>
                ) : null}
                <div>
                    <Switch
                        label={t('fees.entry.active')}
                        hint={
                            isHeld
                                ? t('fees.error.speciality_in_use', {
                                      n: doctors,
                                  })
                                : t('fees.entry.active_hint')
                        }
                        checked={isActive}
                        onCheckedChange={setActive}
                        disabled={isHeld}
                    />
                    <FieldError>{errors.is_active}</FieldError>
                </div>
                {isSwitchedOff ? (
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
                ) : null}
            </form>
        </Sheet>
    );
}
