// WB-05: the public profile of one doctor (plan-WP-10 decisions 27, 29, 30; lead decisions G8, G9). It
// shows what the contract sends and nothing more: no slots, no reply time. Ratings stand here only while they
// are switched on and there are enough (plan-WP-15 decision 38). The slot picker (WP-12) belongs in the card of
// time and fee. On a phone that card stands before the text, and the button stays at hand.
import { Head, Link } from '@inertiajs/react';
import { CalendarClock, ChevronLeft, IdCard, Languages } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { Avatar } from '@/kit/display/avatar';
import { Badge } from '@/kit/display/badge';
import { DateText, MoneyText } from '@/kit/display/text';
import { applyDigits, formatMoney, formatNumber } from '@/kit/i18n/format';
import { useLowData } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { SampleDataRibbon } from '@/kit/navigation/bars';
import { languageLabel } from '@/site/language-label';
import { SiteShell } from '@/site/site-shell';
import { cn } from '@/lib/utils';
import type {
    SiteDoctorFee,
    SiteDoctorPageProps,
    SiteDoctorReviews,
} from '@/types/site-pages';

const card =
    'rounded-lg border border-border-default bg-surface-card p-6 max-md:p-4';

function Fact({
    icon,
    label,
    children,
}: {
    icon: LucideIcon;
    label: string;
    children: ReactNode;
}) {
    return (
        <div className="relative flex flex-wrap gap-x-2 pl-9">
            <dt className="text-text-secondary">
                <Icon
                    icon={icon}
                    tone="primary"
                    className="absolute top-0.5 left-0"
                />
                {label}
            </dt>
            <dd className="min-w-0 break-words text-text-primary">
                {children}
            </dd>
        </div>
    );
}

/** A photo as the design has it: a circle on a phone, a tall picture beside the name from 768 px. */
const photoBox =
    'size-28 shrink-0 rounded-full object-cover md:h-65 md:w-55 md:rounded-md';

function Photo({
    name,
    alt,
    src,
    small,
}: {
    /** Without the title: its first letters stand for the photo. */
    name: string;
    alt: string;
    src: string | null;
    small: string | null;
}) {
    const lowData = useLowData();
    const picture = src ?? small;

    // Low data: initials, and no photo is asked for (FR-WEB-06).
    if (lowData || picture === null) {
        return (
            <Avatar
                name={name}
                size="l"
                className={cn(photoBox, 'text-title md:text-display')}
            />
        );
    }

    return (
        <picture className="contents">
            {small === null ? null : (
                // Hidden, or it takes a gap of the row for itself; the browser reads it all the same.
                <source
                    media="(max-width: 767px)"
                    srcSet={small}
                    className="hidden"
                />
            )}
            <img
                src={picture}
                alt={alt}
                className={cn(photoBox, 'bg-surface-primary-subtle')}
            />
        </picture>
    );
}

/** The fee rows as the contract gives them; the speciality is named only where there are two or more. */
function Fees({ fees }: { fees: readonly SiteDoctorFee[] }) {
    const { t } = useI18n();
    const specialities = [...new Set(fees.map((fee) => fee.speciality))];

    return specialities.map((speciality) => (
        <div key={speciality} className="flex flex-col gap-1">
            {specialities.length > 1 ? (
                <h4 className="text-body-strong text-text-primary">
                    {speciality}
                </h4>
            ) : null}
            <dl className="flex flex-col divide-y divide-border-default">
                {fees
                    .filter((fee) => fee.speciality === speciality)
                    .map(({ kind, mode, taka }) => (
                        <div
                            key={`${kind} ${mode}`}
                            className="flex items-center justify-between gap-4 py-2.5"
                        >
                            <dt className="min-w-0 text-body text-text-primary">
                                {t(`site.doctor.kind.${kind}`)}
                                <span className="block text-caption-regular text-text-secondary">
                                    {t(`site.doctor.mode.${mode}`)}
                                </span>
                            </dt>
                            <dd className="text-h2 text-text-primary">
                                <MoneyText taka={taka} />
                            </dd>
                        </div>
                    ))}
            </dl>
        </div>
    ));
}

/** Without a date, a name or the stars of one of them: nobody can be recognised by it. */
function Reviews({ reviews }: { reviews: SiteDoctorReviews }) {
    const { t, digits, grouping } = useI18n();

    return (
        <section
            aria-labelledby="doctor-reviews-heading"
            className={cn(card, 'flex flex-col gap-3')}
        >
            <h2
                id="doctor-reviews-heading"
                className="text-h2 text-text-primary"
            >
                {t('site.doctor.reviews')}
            </h2>
            <p className="text-body-strong text-text-primary">
                {t('site.doctor.rating', {
                    average: applyDigits(reviews.average, digits),
                    most: applyDigits('5', digits),
                    count: formatNumber(reviews.reviews, { digits, grouping }),
                })}
            </p>
            {reviews.words.length === 0 ? null : (
                <ul className="flex flex-col divide-y divide-border-default">
                    {reviews.words.map((words, place) => (
                        <li
                            key={`${place} ${words}`}
                            className="max-w-prose py-2.5 text-body break-words whitespace-pre-line text-text-primary last:pb-0"
                        >
                            {words}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

export default function Doctor({
    site,
    seo,
    doctor,
    reviews,
    bookHref,
}: SiteDoctorPageProps) {
    const { t, locale, digits, grouping } = useI18n();
    const name = [doctor.title, doctor.name].filter(Boolean).join(' ');
    const feeFrom =
        doctor.feeFromTaka === null
            ? null
            : t('data.doctor.fee_from', {
                  amount: formatMoney(doctor.feeFromTaka, { digits, grouping }),
              });
    const nextFree =
        doctor.nextFreeAt === null ? (
            t('data.doctor.no_free_time')
        ) : (
            <DateText value={doctor.nextFreeAt} mode="datetime" />
        );
    const book = (className: string) => (
        <Button asChild className={cn('min-h-12', className)}>
            <Link href={bookHref}>{t('site.doctors.book')}</Link>
        </Button>
    );

    return (
        <SiteShell frame={site} banner={<SampleDataRibbon />}>
            <Head title={seo.title} />
            <div className="mx-auto w-full max-w-[90rem] px-30 pt-8 pb-12 max-xl:px-6 max-md:px-4 max-md:pt-4 max-md:pb-8">
                <Link
                    href={site.bookHref}
                    className="mb-3 inline-flex min-h-touch items-center gap-1 rounded-sm text-label text-text-link hover:underline"
                >
                    <Icon icon={ChevronLeft} size="sm" />
                    {t('site.doctors.see_all')}
                </Link>
                <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_25rem] lg:grid-rows-[auto_1fr] lg:gap-x-8">
                    <div
                        className={cn(
                            card,
                            'flex gap-6 max-md:flex-col max-md:items-center max-md:gap-4',
                        )}
                    >
                        <Photo
                            name={doctor.name}
                            alt={t('data.avatar.photo_of', { name })}
                            src={doctor.photoUrl}
                            small={doctor.photoSmallUrl}
                        />
                        <div className="flex min-w-0 flex-1 flex-col gap-3 max-md:w-full">
                            <div className="flex flex-col gap-1 max-md:items-center max-md:text-center">
                                <div className="flex max-w-full flex-wrap items-center gap-x-3 gap-y-1 max-md:justify-center">
                                    <h1 className="min-w-0 text-h1 break-words text-text-primary">
                                        {name}
                                    </h1>
                                    {doctor.isSample ? (
                                        <Badge tone="sample">
                                            {t('data.doctor.sample')}
                                        </Badge>
                                    ) : null}
                                </div>
                                {doctor.qualificationLine ? (
                                    <p className="text-body-strong break-words text-text-primary">
                                        {doctor.qualificationLine}
                                    </p>
                                ) : null}
                                {doctor.specialities.length > 0 ? (
                                    <p className="text-body break-words text-text-secondary">
                                        <span className="sr-only">
                                            {t('data.doctor.speciality')}:{' '}
                                        </span>
                                        <span>
                                            {doctor.specialities.join(', ')}
                                        </span>
                                    </p>
                                ) : null}
                            </div>
                            <dl className="flex flex-col gap-2.5 text-body max-md:border-t max-md:border-border-default max-md:pt-4">
                                <Fact
                                    icon={IdCard}
                                    label={t('data.doctor.bmdc')}
                                >
                                    {doctor.bmdcNumber}
                                </Fact>
                                {doctor.languages.length > 0 ? (
                                    <Fact
                                        icon={Languages}
                                        label={t('data.doctor.languages')}
                                    >
                                        {doctor.languages
                                            .map((code) =>
                                                languageLabel(code, locale, t),
                                            )
                                            .join(', ')}
                                    </Fact>
                                ) : null}
                            </dl>
                        </div>
                    </div>
                    <section
                        aria-labelledby="doctor-fee-heading"
                        className={cn(
                            card,
                            'flex flex-col gap-4 shadow-card lg:sticky lg:top-22 lg:col-start-2 lg:row-span-2 lg:row-start-1',
                        )}
                    >
                        <h2
                            id="doctor-fee-heading"
                            className="text-h2 text-text-primary"
                        >
                            {t('site.doctor.time_and_fee')}
                        </h2>
                        <div className="flex items-start gap-3 rounded-md bg-surface-primary-subtle p-4">
                            <Icon
                                icon={CalendarClock}
                                tone="primary"
                                className="mt-0.5"
                            />
                            <p className="min-w-0 text-body text-text-primary">
                                {doctor.nextFreeAt === null ? null : (
                                    <span className="block text-caption-regular text-text-secondary">
                                        {t('data.doctor.next_free')}
                                    </span>
                                )}
                                <span className="text-body-strong">
                                    {nextFree}
                                </span>
                            </p>
                        </div>
                        {doctor.fees.length > 0 ? (
                            <div className="flex flex-col gap-2">
                                <h3 className="text-label text-text-secondary">
                                    {t('site.doctor.fees')}
                                </h3>
                                <Fees fees={doctor.fees} />
                            </div>
                        ) : feeFrom === null ? null : (
                            <p className="text-h2 text-text-primary">
                                {feeFrom}
                            </p>
                        )}
                        {book('w-full max-lg:hidden')}
                    </section>
                    <div className="flex min-w-0 flex-col gap-6 lg:col-start-1">
                        {doctor.bio ? (
                            <section
                                aria-labelledby="doctor-about-heading"
                                className={cn(card, 'flex flex-col gap-3')}
                            >
                                <h2
                                    id="doctor-about-heading"
                                    className="text-h2 text-text-primary"
                                >
                                    {t('site.doctor.about')}
                                </h2>
                                <p className="max-w-prose text-body break-words whitespace-pre-line text-text-secondary">
                                    {doctor.bio}
                                </p>
                            </section>
                        ) : null}
                        {doctor.qualifications.length > 0 ? (
                            <section
                                aria-labelledby="doctor-qualifications-heading"
                                className={cn(card, 'flex flex-col gap-3')}
                            >
                                <h2
                                    id="doctor-qualifications-heading"
                                    className="text-h2 text-text-primary"
                                >
                                    {t('site.doctor.qualifications')}
                                </h2>
                                <ul className="flex flex-col divide-y divide-border-default">
                                    {doctor.qualifications.map(
                                        ({ degree, institute, year }) => (
                                            <li
                                                key={`${degree} ${institute} ${year}`}
                                                className="flex flex-col py-2.5 first:pt-0 last:pb-0"
                                            >
                                                <span className="text-body-strong break-words text-text-primary">
                                                    {degree}
                                                </span>
                                                {institute === null &&
                                                year === null ? null : (
                                                    <span className="text-body break-words text-text-secondary">
                                                        {[
                                                            institute,
                                                            year === null
                                                                ? null
                                                                : applyDigits(
                                                                      String(
                                                                          year,
                                                                      ),
                                                                      digits,
                                                                  ),
                                                        ]
                                                            .filter(Boolean)
                                                            .join(', ')}
                                                    </span>
                                                )}
                                            </li>
                                        ),
                                    )}
                                </ul>
                            </section>
                        ) : null}
                        {reviews === null ? null : (
                            <Reviews reviews={reviews} />
                        )}
                    </div>
                </div>
            </div>
            {/* A phone and a tablet: the button stays at the lower edge until the foot of the page. */}
            <div className="sticky bottom-0 z-10 border-t border-border-default bg-surface-card pb-[env(safe-area-inset-bottom)] shadow-raised lg:hidden">
                <div className="mx-auto flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-6 py-3 max-md:px-4">
                    {feeFrom === null ? null : (
                        <p className="text-body-strong text-text-primary">
                            {feeFrom}
                        </p>
                    )}
                    {book('grow md:grow-0')}
                </div>
            </div>
        </SiteShell>
    );
}
