// DoctorIdentity (plan-WP-11, group B; no Figma frame yet, built from the kit): who a doctor is, in one place. The
// name, title, BMDC number, degrees and specialities are the fields the prescription needs too (BMDC 7.2), so WP-16 and
// WP-17 use this block and write no second one. It only shows; it never holds a phone number.
import type { ReactNode } from 'react';
import { Badge } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    DoctorSex,
    DoctorSpecialityItem,
    QualificationItem,
} from '@/types/doctors-pages';

export type DoctorIdentityData = {
    /** Left out where the page title already says them. */
    name?: string;
    title?: string | null;
    bmdcNumber?: string;
    sex: DoctorSex;
    languages: string[];
    bioBn: string | null;
    bioEn: string | null;
    photoUrl: string | null;
    qualifications: QualificationItem[];
    specialities: DoctorSpecialityItem[];
};

const LANGUAGES = ['bn', 'en', 'hi', 'ur', 'ar'] as const;

export function DoctorIdentity({
    doctor,
    photoName,
}: {
    doctor: DoctorIdentityData;
    /** Whose photo it is, for a screen reader. */
    photoName: string;
}) {
    const { t, locale } = useI18n();
    const none = (
        <span className="text-text-secondary">
            {t('doctors_admin.identity.none')}
        </span>
    );
    const language = (code: string) =>
        LANGUAGES.find((known) => known === code) === undefined
            ? code
            : t(`doctors_admin.identity.language.${code}`);

    return (
        <div className="flex flex-col gap-6 sm:flex-row">
            {doctor.photoUrl === null ? (
                <div className="flex size-32 shrink-0 items-center justify-center rounded-lg bg-surface-sunken p-3 text-center text-small text-text-secondary">
                    {t('doctors_admin.identity.photo.none')}
                </div>
            ) : (
                <img
                    src={doctor.photoUrl}
                    alt={t('doctors_admin.identity.photo', { name: photoName })}
                    className="size-32 shrink-0 rounded-lg bg-surface-sunken object-cover"
                    referrerPolicy="no-referrer"
                />
            )}
            <dl className="grid min-w-0 flex-1 gap-4 sm:grid-cols-2">
                {doctor.name === undefined ? null : (
                    <Fact label={t('doctors_admin.identity.name')}>
                        {doctor.name}
                    </Fact>
                )}
                {doctor.title === undefined ? null : (
                    <Fact label={t('doctors_admin.identity.title_field')}>
                        {doctor.title ?? none}
                    </Fact>
                )}
                {doctor.bmdcNumber === undefined ? null : (
                    <Fact label={t('doctors_admin.identity.bmdc')}>
                        <span className="text-mono">{doctor.bmdcNumber}</span>
                    </Fact>
                )}
                <Fact label={t('doctors_admin.identity.sex')}>
                    {t(`doctors_admin.identity.sex.${doctor.sex}`)}
                </Fact>
                <Fact label={t('doctors_admin.identity.languages')}>
                    {doctor.languages.length === 0
                        ? none
                        : doctor.languages.map(language).join(', ')}
                </Fact>
                <Fact label={t('doctors_admin.identity.specialities')}>
                    {doctor.specialities.length === 0 ? (
                        none
                    ) : (
                        <ul className="flex flex-col gap-1">
                            {doctor.specialities.map((speciality) => (
                                <li
                                    key={speciality.id}
                                    className="flex flex-wrap items-center gap-2"
                                >
                                    {speciality.name[locale]}
                                    {speciality.isPrimary ? (
                                        <Badge tone="primary">
                                            {t(
                                                'doctors_admin.identity.primary',
                                            )}
                                        </Badge>
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                    )}
                </Fact>
                <Fact label={t('doctors_admin.identity.degrees')} wide>
                    {doctor.qualifications.length === 0 ? (
                        <span className="text-text-secondary">
                            {t('doctors_admin.identity.degrees.none')}
                        </span>
                    ) : (
                        <ul className="flex flex-col gap-1">
                            {doctor.qualifications.map((item, index) => (
                                <li key={index}>
                                    {[item.degree, item.institute, item.year]
                                        .filter(Boolean)
                                        .join(', ')}
                                </li>
                            ))}
                        </ul>
                    )}
                </Fact>
                <Fact label={t('doctors_admin.identity.bio_bn')} wide>
                    {doctor.bioBn ? (
                        <span lang="bn" className="whitespace-pre-line">
                            {doctor.bioBn}
                        </span>
                    ) : (
                        none
                    )}
                </Fact>
                <Fact label={t('doctors_admin.identity.bio_en')} wide>
                    {doctor.bioEn ? (
                        <span lang="en" className="whitespace-pre-line">
                            {doctor.bioEn}
                        </span>
                    ) : (
                        none
                    )}
                </Fact>
            </dl>
        </div>
    );
}

function Fact({
    label,
    wide = false,
    children,
}: {
    label: string;
    wide?: boolean;
    children: ReactNode;
}) {
    return (
        <div
            className={
                wide
                    ? 'flex min-w-0 flex-col gap-1 sm:col-span-2'
                    : 'flex min-w-0 flex-col gap-1'
            }
        >
            <dt className="text-small text-text-secondary">{label}</dt>
            <dd className="text-body break-words text-text-primary">
                {children}
            </dd>
        </div>
    );
}
