// The documents a doctor must send (plan-WP-11 decision 15; R9 L5; group B; no Figma frame yet, built from the kit): the
// third tab of AD-13. A type is never deleted, only switched off, and the BMDC registration is always asked for.
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { Badge } from '@/kit/display/badge';
import { PATCH, RestOfErrors } from '@/kit/doctors/form-parts';
import { Sheet } from '@/kit/feedback/sheet';
import { StateBlock } from '@/kit/feedback/state-block';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { Switch } from '@/kit/forms/switch';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    DocumentFormat,
    DocumentTypeRow,
    DocumentTypesPageProps,
} from '@/types/doctors-pages';

/** The one code that may never hold a number (R9, L5). */
const NID = 'nid';

export default function DoctorDocumentTypes({
    types,
    formats,
    actions,
}: DocumentTypesPageProps) {
    const { t, locale } = useI18n();
    const { run, dialog } = useAdminRun();
    // The row as it was when the form opened: its values and its version stay together until the form closes.
    const [editing, setEditing] = useState<DocumentTypeRow | 'new' | null>(
        null,
    );

    return (
        <AdminPage
            title={t('doctors_admin.types.title')}
            activeKey="specialities"
            description={t('doctors_admin.types.description')}
            back={{
                href: actions.specialities,
                label: t('doctors_admin.types.specialities'),
            }}
            actions={
                <Button icon={Plus} onClick={() => setEditing('new')}>
                    {t('doctors_admin.types.add')}
                </Button>
            }
            dialog={dialog}
        >
            {types.length === 0 ? (
                <StateBlock
                    kind="empty"
                    title={t('doctors_admin.types.empty')}
                />
            ) : (
                <ul
                    aria-label={t('doctors_admin.types.caption')}
                    className="flex flex-col gap-4"
                >
                    {types.map((type) => (
                        <li key={type.code}>
                            <TypeCard
                                type={type}
                                name={type.name[locale]}
                                onEdit={() => setEditing(type)}
                            />
                        </li>
                    ))}
                </ul>
            )}
            {editing === null ? null : (
                <TypeForm
                    type={editing === 'new' ? null : editing}
                    formats={formats}
                    createUrl={actions.create.url}
                    nextSort={
                        Math.max(0, ...types.map((type) => type.sort)) + 10
                    }
                    run={run}
                    onClose={() => setEditing(null)}
                />
            )}
        </AdminPage>
    );
}

function TypeCard({
    type,
    name,
    onEdit,
}: {
    type: DocumentTypeRow;
    name: string;
    onEdit: () => void;
}) {
    const { t } = useI18n();
    const asked = type.isRequired ? type.requiredWhen : 'optional';

    return (
        <AdminCard
            title={name}
            actions={
                type.isLocked ? undefined : (
                    <Button
                        variant="secondary"
                        aria-label={t('doctors_admin.types.edit.name', {
                            name,
                        })}
                        onClick={onEdit}
                    >
                        {t('doctors_admin.types.edit')}
                    </Button>
                )
            }
        >
            <span className="flex flex-wrap gap-2">
                <Badge tone={type.isActive ? 'success' : 'neutral'}>
                    {type.isActive
                        ? t('doctors_admin.types.on')
                        : t('doctors_admin.types.off')}
                </Badge>
                {type.isLocked ? (
                    <Badge tone="info">
                        {t('doctors_admin.types.locked.badge')}
                    </Badge>
                ) : null}
            </span>
            {type.isLocked ? (
                <p className="text-body text-text-secondary">
                    {t('doctors_admin.types.locked')}
                </p>
            ) : null}
            <dl className="grid gap-4 sm:grid-cols-3">
                {[
                    [
                        t('doctors_admin.types.column.asked'),
                        t(`doctors_admin.types.asked.${asked}`),
                    ],
                    [
                        t('doctors_admin.types.column.formats'),
                        type.accepts
                            .map((format) =>
                                t(`doctors_admin.types.format.${format}`),
                            )
                            .join(', '),
                    ],
                    [
                        t('doctors_admin.types.column.also'),
                        [
                            type.hasNumber
                                ? t('doctors_admin.types.form.has_number')
                                : null,
                            type.hasExpiry
                                ? t('doctors_admin.types.form.has_expiry')
                                : null,
                        ]
                            .filter(Boolean)
                            .join(', ') || t('doctors_admin.types.also.none'),
                    ],
                ].map(([label, value]) => (
                    <div key={label} className="flex min-w-0 flex-col gap-1">
                        <dt className="text-small text-text-secondary">
                            {label}
                        </dt>
                        <dd className="text-body break-words text-text-primary">
                            {value}
                        </dd>
                    </div>
                ))}
            </dl>
        </AdminCard>
    );
}

function TypeForm({
    type: shown,
    formats,
    createUrl,
    nextSort,
    run,
    onClose,
}: {
    type: DocumentTypeRow | null;
    formats: DocumentFormat[];
    createUrl: string;
    nextSort: number;
    run: RunAction;
    onClose: () => void;
}) {
    const { t, locale } = useI18n();
    const [type] = useState(shown);
    const [nameBn, setNameBn] = useState(type?.name.bn ?? '');
    const [nameEn, setNameEn] = useState(type?.name.en ?? '');
    const [isRequired, setIsRequired] = useState(type?.isRequired ?? false);
    const [requiredWhen, setRequiredWhen] = useState<
        DocumentTypeRow['requiredWhen']
    >(type?.requiredWhen ?? 'always');
    const [accepts, setAccepts] = useState<DocumentFormat[]>(
        type?.accepts ?? formats,
    );
    const [hasNumber, setHasNumber] = useState(type?.hasNumber ?? false);
    const [hasExpiry, setHasExpiry] = useState(type?.hasExpiry ?? false);
    const [sort, setSort] = useState(String(type?.sort ?? nextSort));
    const [isActive, setIsActive] = useState(type?.isActive ?? true);
    const [reason, setReason] = useState('');
    const [isBusy, setIsBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const isNid = type?.code === NID;

    const send = () => {
        const place = applyDigits(sort.trim(), 'latin');
        const found: Record<string, string> = {};
        const missing = t('forms.required');

        for (const [field, value] of [
            ['name_bn', nameBn],
            ['name_en', nameEn],
            ['reason', reason],
        ]) {
            if (value.trim() === '') {
                found[field] = missing;
            }
        }
        if (accepts.length === 0) {
            found.accepts = t('doctors_admin.types.form.accepts.missing');
        }
        if (!/^\d{1,4}$/.test(place) || Number(place) > 1000) {
            found.sort = t('doctors_admin.types.form.sort.wrong');
        }
        setErrors(found);

        if (Object.keys(found).length > 0) {
            return;
        }

        setIsBusy(true);
        run(
            {
                method: type === null ? 'post' : PATCH,
                url: type === null ? createUrl : type.save.url,
                data: {
                    name_bn: nameBn.trim(),
                    name_en: nameEn.trim(),
                    is_required: isRequired,
                    required_when: requiredWhen,
                    accepts,
                    has_number: isNid ? false : hasNumber,
                    has_expiry: hasExpiry,
                    sort: Number(place),
                    is_active: isActive,
                    reason: reason.trim(),
                    ...(type === null ? {} : { version: type.version }),
                },
            },
            {
                onSuccess: onClose,
                onDeferred: onClose,
                onError: setErrors,
                onFinish: () => setIsBusy(false),
            },
        );
    };

    return (
        <Sheet
            open
            onOpenChange={(next) => (next ? undefined : onClose())}
            title={
                type === null
                    ? t('doctors_admin.types.add')
                    : t('doctors_admin.types.edit.name', {
                          name: type.name[locale],
                      })
            }
            footer={
                <Button className="w-full" loading={isBusy} onClick={send}>
                    {t('doctors_admin.types.form.save')}
                </Button>
            }
        >
            <div className="flex flex-col gap-4 px-4 pt-1 pb-2">
                <RestOfErrors
                    errors={errors}
                    shown={['name_bn', 'name_en', 'accepts', 'sort', 'reason']}
                />
                <FormField
                    label={t('doctors_admin.types.form.name_bn')}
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
                    label={t('doctors_admin.types.form.name_en')}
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
                <Switch
                    label={t('doctors_admin.types.form.required')}
                    hint={t('doctors_admin.types.form.required.hint')}
                    checked={isRequired}
                    onCheckedChange={setIsRequired}
                />
                {isRequired ? (
                    <FormField
                        label={t('doctors_admin.types.form.required_when')}
                        required
                    >
                        {(control) => (
                            <Select
                                {...control}
                                placeholder={false}
                                value={requiredWhen}
                                onChange={(event) =>
                                    setRequiredWhen(
                                        event.target
                                            .value as DocumentTypeRow['requiredWhen'],
                                    )
                                }
                                options={(
                                    ['always', 'non_gp_speciality'] as const
                                ).map((value) => ({
                                    value,
                                    label: t(
                                        `doctors_admin.types.asked.${value}`,
                                    ),
                                }))}
                            />
                        )}
                    </FormField>
                ) : null}
                <fieldset className="flex flex-col gap-3">
                    <legend className="mb-2 text-label text-text-primary">
                        {t('doctors_admin.types.form.accepts')}
                    </legend>
                    {formats.map((format) => (
                        <Checkbox
                            key={format}
                            label={t(`doctors_admin.types.format.${format}`)}
                            checked={accepts.includes(format)}
                            onCheckedChange={(checked) =>
                                setAccepts((all) =>
                                    checked === true
                                        ? [...all, format]
                                        : all.filter((item) => item !== format),
                                )
                            }
                        />
                    ))}
                    {errors.accepts ? (
                        <p role="alert" className="text-small text-text-danger">
                            {errors.accepts}
                        </p>
                    ) : null}
                </fieldset>
                <Switch
                    label={t('doctors_admin.types.form.has_number')}
                    hint={
                        isNid
                            ? t('doctors_admin.types.form.has_number.nid')
                            : t('doctors_admin.types.form.has_number.hint')
                    }
                    checked={isNid ? false : hasNumber}
                    disabled={isNid}
                    onCheckedChange={setHasNumber}
                />
                <Switch
                    label={t('doctors_admin.types.form.has_expiry')}
                    checked={hasExpiry}
                    onCheckedChange={setHasExpiry}
                />
                <FormField
                    label={t('doctors_admin.types.form.sort')}
                    hint={t('doctors_admin.types.form.sort.hint')}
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
                <Switch
                    label={t('doctors_admin.types.form.active')}
                    checked={isActive}
                    onCheckedChange={setIsActive}
                />
                <FormField
                    label={t('doctors_admin.types.form.reason')}
                    error={errors.reason}
                    required
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={3}
                            maxLength={500}
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                        />
                    )}
                </FormField>
            </div>
        </Sheet>
    );
}
