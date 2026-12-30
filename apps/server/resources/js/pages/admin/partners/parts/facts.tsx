// The facts of a partner: its name, its phone, where it stands and which upazilas it goes to. Saved with the version the page was given.
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { keepUnlessStale } from '@/kit/data/stale-write';
import { useVersionedForm } from '@/kit/data/use-versioned-form';
import { ChangedElsewhere } from '@/kit/data/versioned-form';
import { Checkbox } from '@/kit/forms/checkbox';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { AreaChoices } from '@/types/accounts-pages';
import type { OfficePartner, PartnerStatus } from '@/types/service-pages';

export const STATUS_TONE = {
    active: 'success',
    paused: 'warning',
    ended: 'neutral',
} as const satisfies Record<PartnerStatus, string>;

type Facts = {
    name: string;
    phone: string;
    address: string;
    upazila: string;
    areas: string[];
};

const factsOf = (partner: OfficePartner): Facts => ({
    name: partner.name,
    phone: partner.phone ?? '',
    address: partner.address ?? '',
    upazila: partner.upazilaId ?? '',
    areas: [...partner.areasServed].sort(),
});

const same = (a: Facts, b: Facts) => JSON.stringify(a) === JSON.stringify(b);

export function PartnerFacts({
    partner,
    areas,
    url,
}: {
    partner: OfficePartner;
    areas: AreaChoices;
    /** Null: the partner has ended, and nothing changes any more. */
    url: string | null;
}) {
    const { t } = useI18n();
    const form = useVersionedForm<Facts>(
        { version: partner.version, values: factsOf(partner) },
        same,
    );
    const { typed } = form;
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const change = (part: Partial<Facts>) =>
        form.setTyped((now) => ({ ...now, ...part }));

    const save = () => {
        if (url === null || busy) {
            return;
        }

        router.visit(url, {
            method: 'put',
            data: {
                name: typed.name.trim(),
                phone: typed.phone.trim(),
                address: typed.address.trim(),
                upazila_id: typed.upazila,
                areas_served: typed.areas,
                version: form.version,
            },
            preserveScroll: true,
            preserveState: keepUnlessStale,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onError: (sent) => setErrors(sent as Record<string, string>),
            onSuccess: () => setErrors({}),
        });
    };

    return (
        <AdminCard title={t('partners.facts')}>
            {form.outdated ? <ChangedElsewhere onReload={form.refill} /> : null}
            <form
                noValidate
                className="flex flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    save();
                }}
            >
                <FormField
                    label={t('partners.name')}
                    error={errors.name}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            maxLength={120}
                            disabled={url === null}
                            value={typed.name}
                            onChange={(event) =>
                                change({ name: event.target.value })
                            }
                        />
                    )}
                </FormField>
                <FormField label={t('partners.phone')} error={errors.phone}>
                    {(control) => (
                        <TextInput
                            {...control}
                            inputMode="tel"
                            maxLength={25}
                            disabled={url === null}
                            value={typed.phone}
                            onChange={(event) =>
                                change({ phone: event.target.value })
                            }
                        />
                    )}
                </FormField>
                <FormField label={t('partners.address')} error={errors.address}>
                    {(control) => (
                        <TextInput
                            {...control}
                            maxLength={300}
                            disabled={url === null}
                            value={typed.address}
                            onChange={(event) =>
                                change({ address: event.target.value })
                            }
                        />
                    )}
                </FormField>
                <PlaceOf
                    areas={areas}
                    value={typed.upazila}
                    error={errors.upazila_id}
                    disabled={url === null}
                    onChange={(upazila) => change({ upazila })}
                />
                <AreasServed
                    areas={areas}
                    value={typed.areas}
                    error={errors.areas_served}
                    disabled={url === null}
                    onChange={(next) => change({ areas: next })}
                />
                {url === null ? null : (
                    <Button
                        type="submit"
                        loading={busy}
                        disabled={!form.touched || typed.name.trim().length < 2}
                        className="self-start max-sm:self-stretch"
                    >
                        {t('common.actions.save')}
                    </Button>
                )}
            </form>
        </AdminCard>
    );
}

function PlaceOf({
    areas,
    value,
    error,
    disabled,
    onChange,
}: {
    areas: AreaChoices;
    value: string;
    error?: string;
    disabled: boolean;
    onChange: (upazila: string) => void;
}) {
    const { t } = useI18n();
    const [chosen, setChosen] = useState<string | null>(null);
    const district =
        chosen ??
        areas.upazilas.find((one) => one.id === value)?.districtId ??
        '';

    return (
        <div className="grid gap-4 sm:grid-cols-2">
            <FormField label={t('partners.district')}>
                {(control) => (
                    <Select
                        {...control}
                        disabled={disabled}
                        value={district}
                        placeholder={t('partners.choose')}
                        options={areas.districts.map((one) => ({
                            value: one.id,
                            label: one.name,
                        }))}
                        onChange={(event) => {
                            setChosen(event.target.value);
                            onChange('');
                        }}
                    />
                )}
            </FormField>
            <FormField label={t('partners.upazila')} error={error}>
                {(control) => (
                    <Select
                        {...control}
                        disabled={disabled || district === ''}
                        value={value}
                        placeholder={t('partners.choose')}
                        options={areas.upazilas
                            .filter((one) => one.districtId === district)
                            .map((one) => ({ value: one.id, label: one.name }))}
                        onChange={(event) => onChange(event.target.value)}
                    />
                )}
            </FormField>
        </div>
    );
}

/** One district at a time: its upazilas to tick, and below it what is ticked in the whole country. */
function AreasServed({
    areas,
    value,
    error,
    disabled,
    onChange,
}: {
    areas: AreaChoices;
    value: string[];
    error?: string;
    disabled: boolean;
    onChange: (areas: string[]) => void;
}) {
    const { t } = useI18n();
    const [district, setDistrict] = useState('');
    const here = areas.upazilas.filter((one) => one.districtId === district);
    const names = areas.upazilas
        .filter((one) => value.includes(one.id))
        .map((one) => one.name);
    const put = (ids: string[], isOn: boolean) =>
        onChange(
            [
                ...value.filter((one) => !ids.includes(one)),
                ...(isOn ? ids : []),
            ].sort(),
        );

    return (
        <fieldset className="flex flex-col gap-3">
            <legend className="text-label text-text-primary">
                {t('partners.areas')}
            </legend>
            <p className="text-body text-text-secondary">
                {names.length === 0 ? t('partners.no_areas') : names.join(', ')}
            </p>
            <FormField label={t('partners.areas_district')}>
                {(control) => (
                    <Select
                        {...control}
                        disabled={disabled}
                        value={district}
                        placeholder={t('partners.choose')}
                        options={areas.districts.map((one) => ({
                            value: one.id,
                            label: one.name,
                        }))}
                        onChange={(event) => setDistrict(event.target.value)}
                    />
                )}
            </FormField>
            {here.length === 0 ? null : (
                <div className="grid gap-2 sm:grid-cols-2">
                    <Checkbox
                        label={t('partners.areas_all')}
                        disabled={disabled}
                        checked={here.every((one) => value.includes(one.id))}
                        onCheckedChange={(checked) =>
                            put(
                                here.map((one) => one.id),
                                checked === true,
                            )
                        }
                    />
                    {here.map((one) => (
                        <Checkbox
                            key={one.id}
                            label={one.name}
                            disabled={disabled}
                            checked={value.includes(one.id)}
                            onCheckedChange={(checked) =>
                                put([one.id], checked === true)
                            }
                        />
                    ))}
                </div>
            )}
            <FieldError>{error}</FieldError>
        </fieldset>
    );
}
