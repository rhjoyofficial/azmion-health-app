// What the day of a doctor and the page of one patient share (plan-WP-12 decision 6): the words for
// the patient and for the time. No phone, no price and no booking number ever comes here.
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { ConsoleBookingRow } from '@/types/booking-pages';

export function useVisitWords() {
    const { t } = useI18n();
    const format = useFormat();

    return {
        name: (row: ConsoleBookingRow) =>
            row.patientName ?? t('booking_office.row.nameless'),
        /** "34 years, Female", or only what is known. */
        person: (row: ConsoleBookingRow) =>
            [
                row.patientAge === null
                    ? null
                    : row.patientAge === 0
                      ? t('booking_office.own.age_baby')
                      : t('booking_office.own.age', { years: row.patientAge }),
                row.patientSex === null
                    ? null
                    : t(`booking_office.own.sex.${row.patientSex}`),
            ]
                .filter((word) => word !== null)
                .join(', '),
        time: (row: ConsoleBookingRow) =>
            t('booking_office.own.from_to', {
                from: format.time(row.startsAt),
                to: format.time(row.endsAt),
            }),
        kind: (row: ConsoleBookingRow) =>
            `${t(`booking.mode.${row.mode}`)}, ${t(`booking.label.${row.label}`)}`,
    };
}
