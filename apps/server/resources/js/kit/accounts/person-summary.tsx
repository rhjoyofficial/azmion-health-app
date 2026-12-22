// The read-only lines of a person on a profile page (plan-WP-08 decision 48): the values the viewer
// may read but not edit here, as a short list. A value the reader does not get is simply left out.
import type { ReactNode } from 'react';
import { isoToDisplay } from '@/kit/forms/parse';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { AreaChoices, BloodGroup, Sex } from '@/types/accounts-pages';
import type { PersonFieldKey } from './person-fields';

/** One line of a read-only list: the label in grey, the value under it. */
export function SummaryLine({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div className="flex min-w-0 flex-col gap-0.5">
            <dt className="text-small text-text-secondary">{label}</dt>
            <dd className="text-body break-words text-text-primary">
                {children}
            </dd>
        </div>
    );
}

/** "46 years · Female": what every reader of a person gets (display identity). */
export function useAgeAndSex(): (age: number, sex: Sex) => string {
    const { t } = useI18n();

    return (age, sex) =>
        [
            t('accounts.person.age', { n: age }),
            t(`accounts.person.sex_${sex}`),
        ].join(' · ');
}

export function PersonSummary({
    person,
    areas,
    hide = [],
}: {
    person: {
        name: string;
        sex: Sex;
        birthDate?: string;
        upazilaId?: string | null;
        preferredLanguage?: 'bn' | 'en';
        bloodGroup?: BloodGroup | null;
    };
    /** To name the upazila; without it the area line is left out. */
    areas: AreaChoices | null;
    /** The fields the form beside this list already shows. */
    hide?: PersonFieldKey[];
}) {
    const { t, digits } = useI18n();
    const shows = (field: PersonFieldKey) => !hide.includes(field);
    const upazila = areas?.upazilas.find(
        (item) => item.id === person.upazilaId,
    );
    const district = areas?.districts.find(
        (item) => item.id === upazila?.districtId,
    );
    // Each language in its own words, whatever the page language.
    const languageWord = { bn: 'বাংলা', en: 'English' } as const;
    const lines: ReactNode[] = [];

    if (shows('name')) {
        lines.push(
            <SummaryLine key="name" label={t('accounts.person.name')}>
                {person.name}
            </SummaryLine>,
        );
    }

    if (shows('birth_date') && person.birthDate) {
        lines.push(
            <SummaryLine key="birth" label={t('accounts.person.birth_date')}>
                {applyDigits(isoToDisplay(person.birthDate), digits)}
            </SummaryLine>,
        );
    }

    if (shows('sex')) {
        lines.push(
            <SummaryLine key="sex" label={t('accounts.person.sex')}>
                {t(`accounts.person.sex_${person.sex}`)}
            </SummaryLine>,
        );
    }

    if (shows('upazila_id') && upazila) {
        lines.push(
            <SummaryLine key="area" label={t('accounts.person.upazila')}>
                {[upazila.name, district?.name].filter(Boolean).join(', ')}
            </SummaryLine>,
        );
    }

    if (shows('preferred_language') && person.preferredLanguage) {
        lines.push(
            <SummaryLine key="language" label={t('accounts.person.language')}>
                <span lang={person.preferredLanguage}>
                    {languageWord[person.preferredLanguage]}
                </span>
            </SummaryLine>,
        );
    }

    if (shows('blood_group') && person.bloodGroup !== undefined) {
        lines.push(
            <SummaryLine key="blood" label={t('accounts.person.blood_group')}>
                {person.bloodGroup ?? t('accounts.person.blood_unknown')}
            </SummaryLine>,
        );
    }

    if (lines.length === 0) {
        return null;
    }

    return <dl className="grid gap-3 sm:grid-cols-2">{lines}</dl>;
}
