// What the list and the page of a booking both show (plan-WP-12, WB-22): when it is, with whom, and its state in words.
import { CalendarCheck, Clock, Phone, Video, X } from 'lucide-react';
import { Avatar } from '@/kit/display/avatar';
import type { BadgeTone } from '@/kit/display/badge';
import { StatusBadge } from '@/kit/display/status-badge';
import { DateText } from '@/kit/display/text';
import { useLowData } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type {
    BookedDoctor,
    BookingFacts,
    BookingMode,
    BookingStatus,
} from '@/types/booking-pages';

const tones: Record<BookingStatus, BadgeTone> = {
    pending_payment: 'warning',
    confirmed: 'success',
    in_queue: 'info',
    assigned: 'info',
    in_call: 'info',
    completed: 'neutral',
    cancelled: 'danger',
    rescheduled: 'info',
    no_show_patient: 'warning',
    no_show_doctor: 'warning',
    expired: 'neutral',
};

const icons: Partial<Record<BookingStatus, typeof Clock>> = {
    pending_payment: Clock,
    confirmed: CalendarCheck,
    cancelled: X,
};

/** A confirmed consult whose time is over is not "confirmed" to a person who reads it: it says that the time is over. */
export function BookingBadge({
    status,
    isOver = false,
    isMissedCall = false,
}: {
    status: BookingStatus;
    isOver?: boolean;
    /** A call after a dangerous value that did not take place: nobody cancelled it. */
    isMissedCall?: boolean;
}) {
    const { t } = useI18n();
    const over = isOver && status === 'confirmed';

    return (
        <StatusBadge
            status={status}
            map={{
                [status]: {
                    tone: over ? 'neutral' : tones[status],
                    icon: over ? Clock : icons[status],
                    label: isMissedCall
                        ? t('booking_mine.alert_call.state')
                        : over
                          ? t('booking_mine.time_over')
                          : t(`booking.status.${status}`),
                },
            }}
        />
    );
}

/** 0 = Sunday, in Dhaka, whatever the clock of the phone says. Dhaka has no summer time: it is always six hours ahead. */
function weekdayOf(moment: string): number {
    return new Date(new Date(moment).getTime() + 6 * 60 * 60_000).getUTCDay();
}

/** "Sunday 17/01/2027, 9:00 am to 9:30 am". */
export function When({ from, to }: { from: string; to?: string | null }) {
    const { t } = useI18n();

    return (
        <span>
            {t(`forms.calendar.weekday_long.${weekdayOf(from)}`)}{' '}
            <DateText value={from} />,{' '}
            <span className="whitespace-nowrap">
                <DateText value={from} mode="time" />
            </span>
            {to ? (
                <>
                    {' '}
                    {t('booking_mine.until')}{' '}
                    <span className="whitespace-nowrap">
                        <DateText value={to} mode="time" />
                    </span>
                </>
            ) : null}
        </span>
    );
}

export function ModeText({ mode }: { mode: BookingMode }) {
    const { t } = useI18n();

    return (
        <span className="inline-flex items-center gap-1.5">
            <Icon icon={mode === 'video' ? Video : Phone} size="sm" />
            {t(`booking.mode.${mode}`)}
        </span>
    );
}

/** The doctor as the booking knows them. One who left us and was erased has no name any more. */
export function useDoctorName(doctor: BookedDoctor): string {
    const { t } = useI18n();

    return doctor.name === null
        ? t('booking_mine.doctor_nameless')
        : [doctor.title, doctor.name].filter(Boolean).join(' ');
}

export function DoctorLine({
    booking,
    headingLevel,
}: {
    booking: BookingFacts;
    headingLevel: 2 | 3;
}) {
    const { t } = useI18n();
    const lowData = useLowData();
    const name = useDoctorName(booking.doctor);
    const Heading = `h${headingLevel}` as const;

    return (
        <div className="flex min-w-0 items-start gap-3">
            <Avatar
                name={booking.doctor.name ?? name}
                src={lowData ? null : booking.doctor.photoSmallUrl}
                size="l"
            />
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <Heading className="text-body-strong break-words text-text-primary">
                    {name}
                </Heading>
                {booking.doctor.speciality ? (
                    <p className="text-body break-words text-text-primary">
                        {booking.doctor.speciality}
                    </p>
                ) : null}
                {booking.doctor.bmdcNumber ? (
                    <p className="text-small break-words text-text-secondary">
                        {t('data.doctor.bmdc')} {booking.doctor.bmdcNumber}
                    </p>
                ) : null}
            </div>
        </div>
    );
}
