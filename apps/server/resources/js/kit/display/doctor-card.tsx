// The ONE doctor card (shared base of WP-10 and WP-11, plan-WP-10 "Shared base" item 3): the public
// website, the doctors' own screens and the patient web all show a doctor in a list with it. It is
// typed against App\Core\Directory\DoctorCard::toArray() and shows what the server sent, nothing
// more: no fee line without a fee, "No free time listed" without a free time (FR-BKG-04).
import { Link } from '@inertiajs/react';
import { useId } from 'react';
import type { ReactNode } from 'react';
import { formatDateTime, formatMoney } from '@/kit/i18n/format';
import { useLowData } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { Locale, Translate } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { Avatar } from './avatar';
import { Badge } from './badge';

/** The fields of the server's DoctorCard, under the same names (App\Core\Directory\DoctorCard). */
export type DoctorCardData = {
    id: string;
    /** The name without the title. */
    name: string;
    title: string | null;
    /** Same-origin paths, or null. */
    photoUrl: string | null;
    photoSmallUrl: string | null;
    /** Names in the language of the page, the primary one first. */
    specialities: string[];
    qualificationLine: string | null;
    bmdcNumber: string;
    /** Language codes ("bn", "en"). */
    languages: string[];
    sex: string;
    /** The lowest scheduled fee in whole taka, or null. */
    feeFromTaka: number | null;
    /** An ISO moment in UTC, or null: the doctor has no free time listed. */
    nextFreeAt: string | null;
    isSample: boolean;
};

/** Our own words for the two languages of the product; any other code by the browser's own name. */
function languageName(code: string, locale: Locale, t: Translate): string {
    if (code === 'bn') {
        return t('data.doctor.language_bn');
    }
    if (code === 'en') {
        return t('data.doctor.language_en');
    }
    try {
        return (
            new Intl.DisplayNames([locale], { type: 'language' }).of(code) ??
            code
        );
    } catch {
        // Not a language code, or a browser without the names: the code itself, never a broken page.
        return code;
    }
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-wrap gap-x-2">
            <dt className="text-text-secondary">{label}</dt>
            <dd className="min-w-0 break-words text-text-primary">
                {children}
            </dd>
        </div>
    );
}

export function DoctorCard({
    doctor,
    href,
    headingLevel = 3,
    actions,
    className,
}: {
    doctor: DoctorCardData;
    /** The doctor's profile: the name becomes a link to it. */
    href?: string;
    /** The level of the name in the page's outline. */
    headingLevel?: 2 | 3 | 4;
    /** Buttons under the facts ("Book"). */
    actions?: ReactNode;
    className?: string;
}) {
    const { t, locale, digits, grouping } = useI18n();
    const lowData = useLowData();
    const headingId = useId();
    const Heading = `h${headingLevel}` as const;
    const name = (
        <>
            {doctor.title ? <span>{doctor.title}</span> : null}
            {/* The space stands between the two, or a screen reader joins them ("Dr.Rahima"). */}
            {doctor.title ? ' ' : null}
            <span>{doctor.name}</span>
        </>
    );

    return (
        <article
            aria-labelledby={headingId}
            className={cn(
                'flex min-w-0 flex-col gap-3 rounded-md border border-border-default bg-surface-card p-4 shadow-card',
                className,
            )}
        >
            <div className="flex items-start gap-3">
                {/* Low data: initials, and no photo is asked for (FR-WEB-06). */}
                <Avatar
                    name={doctor.name}
                    src={
                        lowData
                            ? null
                            : (doctor.photoSmallUrl ?? doctor.photoUrl)
                    }
                    size="l"
                />
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <Heading
                            id={headingId}
                            className="min-w-0 text-body-strong break-words text-text-primary"
                        >
                            {href === undefined ? (
                                name
                            ) : (
                                <Link
                                    href={href}
                                    className="inline-block min-h-touch max-w-full content-center text-text-link hover:underline"
                                >
                                    {name}
                                </Link>
                            )}
                        </Heading>
                        {doctor.isSample ? (
                            <Badge tone="sample">
                                {t('data.doctor.sample')}
                            </Badge>
                        ) : null}
                    </div>
                    {doctor.specialities.length > 0 ? (
                        <p className="text-body break-words text-text-primary">
                            <span className="sr-only">
                                {t('data.doctor.speciality')}:{' '}
                            </span>
                            <span>{doctor.specialities.join(', ')}</span>
                        </p>
                    ) : null}
                    {doctor.qualificationLine ? (
                        <p className="text-caption-regular break-words text-text-secondary">
                            {doctor.qualificationLine}
                        </p>
                    ) : null}
                </div>
            </div>
            <dl className="flex flex-col gap-1 text-caption-regular">
                <Fact label={t('data.doctor.bmdc')}>{doctor.bmdcNumber}</Fact>
                {doctor.languages.length > 0 ? (
                    <Fact label={t('data.doctor.languages')}>
                        {doctor.languages
                            .map((code) => languageName(code, locale, t))
                            .join(', ')}
                    </Fact>
                ) : null}
                {doctor.nextFreeAt === null ? null : (
                    <Fact label={t('data.doctor.next_free')}>
                        <time dateTime={doctor.nextFreeAt}>
                            {formatDateTime(doctor.nextFreeAt, {
                                digits,
                                grouping,
                            })}
                        </time>
                    </Fact>
                )}
            </dl>
            {doctor.nextFreeAt === null ? (
                <p className="text-caption-regular text-text-secondary">
                    {t('data.doctor.no_free_time')}
                </p>
            ) : null}
            {doctor.feeFromTaka === null ? null : (
                <p className="text-body-strong text-text-primary tabular-nums">
                    {t('data.doctor.fee_from', {
                        amount: formatMoney(doctor.feeFromTaka, {
                            digits,
                            grouping,
                        }),
                    })}
                </p>
            )}
            {actions ? (
                <div className="flex flex-wrap gap-2">{actions}</div>
            ) : null}
        </article>
    );
}
