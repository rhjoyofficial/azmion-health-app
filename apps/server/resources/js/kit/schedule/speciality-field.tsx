// SpecialityField: which speciality of the doctor a working block or extra hours are for. Null is the main one, which
// stands chosen; a doctor with one speciality is not asked.
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { useI18n } from '@/kit/i18n/i18n';
import type { SpecialityChoice } from '@/types/doctors-pages';

export function SpecialityField({
    specialities,
    value,
    onChange,
    error,
}: {
    /** The main one first. */
    specialities: SpecialityChoice[];
    value: string | null;
    onChange: (id: string | null) => void;
    error?: string;
}) {
    const { t, locale } = useI18n();

    if (specialities.length < 2) {
        return null;
    }

    return (
        <FormField label={t('schedule.field.speciality')} error={error}>
            {(control) => (
                <Select
                    {...control}
                    placeholder={false}
                    value={value ?? ''}
                    onChange={(event) => onChange(event.target.value || null)}
                    options={[
                        {
                            value: '',
                            label: t('schedule.block.primary', {
                                name: specialities[0]?.name[locale] ?? '',
                            }),
                        },
                        ...specialities.map((one) => ({
                            value: one.id,
                            label: one.name[locale],
                        })),
                    ]}
                />
            )}
        </FormField>
    );
}
