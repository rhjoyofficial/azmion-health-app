// AD-65 the start page of an open session (plan-WP-24 decisions 23 and 24): who sits there, by name, age and sex alone, what was booked with
// help and is still to come, and the way to a new time.
import { Link } from '@inertiajs/react';
import { Button } from '@/kit/actions/button';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import {
    BookingBadge,
    When,
    useDoctorName,
} from '@/pages/patient/booking/parts';
import type { HelpHomePageProps } from '@/types/assist-pages';
import { useSending, wrap } from './parts';

function Booked({ one }: { one: HelpHomePageProps['bookings'][number] }) {
    const { t } = useI18n();
    const doctor = useDoctorName(one.facts.doctor);

    return (
        <li className="flex flex-col items-start gap-3 py-4">
            <div className="flex min-w-0 flex-col gap-1">
                <p className="text-body-strong wrap-anywhere text-text-primary">
                    {doctor}
                </p>
                {one.facts.startsAt === null ? null : (
                    <p className="text-body text-text-primary">
                        <When from={one.facts.startsAt} />
                    </p>
                )}
                <BookingBadge status={one.facts.status} />
            </div>
            <Button asChild variant="secondary" className={wrap}>
                <Link href={one.url}>
                    {t('assist.open_booking', { doctor })}
                </Link>
            </Button>
        </li>
    );
}

export default function HelpHome({
    patient,
    endsAt,
    bookings,
    bookUrl,
    endUrl,
}: HelpHomePageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const { busy, send } = useSending(run);
    const facts = [
        patient.age === null ? null : t('assist.years', { n: patient.age }),
        patient.sex === null ? null : t(`assist.sex.${patient.sex}`),
    ].filter((one) => one !== null);

    return (
        <AdminPage
            title={t('assist.session')}
            activeKey="help-patients"
            back={{ href: '/hw', label: t('assist.back_all') }}
            dialog={dialog}
            className="max-w-3xl"
        >
            <AdminCard title={patient.name ?? t('assist.ended.unknown')}>
                {facts.length === 0 ? null : (
                    <p className="text-body text-text-primary">
                        {facts.join(', ')}
                    </p>
                )}
                <p className="text-body text-text-secondary">
                    {t('assist.until', { time: format.moment(endsAt) })}
                </p>
                <div className="flex flex-wrap gap-3">
                    <Button asChild className={wrap}>
                        <Link href={bookUrl}>{t('assist.book')}</Link>
                    </Button>
                    <Button
                        variant="secondary"
                        className={wrap}
                        loading={busy === endUrl}
                        onClick={() => send(endUrl)}
                    >
                        {t('assist.end_help')}
                    </Button>
                </div>
            </AdminCard>
            <AdminCard title={t('assist.booked')}>
                {bookings.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('assist.booked_none')}
                    </p>
                ) : (
                    <ul className="flex flex-col divide-y divide-border-default">
                        {bookings.map((one) => (
                            <Booked key={one.id} one={one} />
                        ))}
                    </ul>
                )}
            </AdminCard>
        </AdminPage>
    );
}
