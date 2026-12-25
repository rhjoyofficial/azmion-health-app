// The parts of a duty shift that DC-18 (a doctor's own shifts), AD-14 (the roster) and the duty tab
// of AD-12 show alike: its times in Dhaka, what kind it is, its status, and the way to another week.
import { Link } from '@inertiajs/react';
import {
    ChevronLeft,
    ChevronRight,
    TriangleAlert,
    UserMinus,
    UserX,
} from 'lucide-react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { SeatProblem, ShiftFacts, ShiftSeat } from '@/types/doctors-pages';

const DAY_MS = 86_400_000;

/** "2027-01-17" plus a number of days. */
export function addDays(day: string, days: number): string {
    return new Date(Date.parse(`${day}T00:00:00Z`) + days * DAY_MS)
        .toISOString()
        .slice(0, 10);
}

/** Today when the shown week holds it, else the Monday of that week: a new shift cannot start in the past. */
export function firstOpenDay(monday: string): string {
    const today = dhakaDay(new Date().toISOString());

    return today > monday && today <= addDays(monday, 6) ? today : monday;
}

/** The Dhaka day of a moment; the server sends every moment with the offset of Dhaka. */
export function dhakaDay(moment: string): string {
    return new Date(Date.parse(moment) + 6 * 3_600_000)
        .toISOString()
        .slice(0, 10);
}

/** The words of a shift, in the reader's language and digits. */
export function useShiftWords() {
    const { t, locale } = useI18n();
    const format = useFormat();
    /** "Sunday, 17/01/2027" */
    const day = (iso: string) =>
        t('roster.day.heading', {
            day: t(
                `roster.day.${new Date(`${iso}T00:00:00Z`).getUTCDay() || 7}`,
            ),
            date: format.date(`${iso}T00:00:00+06:00`),
        });

    return {
        day,
        /** "8:00 pm to 8:00 am (18/01/2027)": the end names its day when it is another one. */
        time: ({ startsAt, endsAt }: ShiftFacts) =>
            dhakaDay(startsAt) === dhakaDay(endsAt)
                ? t('roster.time.same_day', {
                      from: format.time(startsAt),
                      to: format.time(endsAt),
                  })
                : t('roster.time.next_day', {
                      from: format.time(startsAt),
                      to: format.time(endsAt),
                      date: format.date(endsAt),
                  }),
        kind: ({ kind, speciality }: ShiftFacts) =>
            speciality === null
                ? t(`roster.kind.${kind}`)
                : t('roster.kind.speciality_of', { name: speciality[locale] }),
    };
}

const TONES: Record<ShiftFacts['status'], BadgeTone> = {
    planned: 'info',
    active: 'success',
    closed: 'neutral',
    cancelled: 'danger',
};

export function ShiftStatusBadge({
    shift,
    isDraft = false,
}: {
    shift: ShiftFacts;
    isDraft?: boolean;
}) {
    const { t } = useI18n();

    return isDraft ? (
        <Badge tone="warning">{t('roster.status.draft')}</Badge>
    ) : (
        <Badge tone={TONES[shift.status]}>
            {t(`roster.status.${shift.status}`)}
        </Badge>
    );
}

export function WeekNav({
    week,
}: {
    week: { monday: string; previousUrl: string; nextUrl: string };
}) {
    const { t } = useI18n();
    const format = useFormat();
    const day = (iso: string) => format.date(`${iso}T00:00:00+06:00`);

    return (
        <nav
            aria-label={t('roster.week.nav')}
            className="flex flex-wrap items-center gap-3"
        >
            <Button asChild variant="secondary" size="sm">
                <Link href={week.previousUrl} preserveScroll>
                    <ChevronLeft aria-hidden className="size-4" />
                    {t('roster.week.previous')}
                </Link>
            </Button>
            <p
                aria-live="polite"
                className="text-label text-text-primary max-sm:order-first max-sm:w-full"
            >
                {t('roster.week.label', {
                    from: day(week.monday),
                    to: day(addDays(week.monday, 6)),
                })}
            </p>
            <Button asChild variant="secondary" size="sm">
                <Link href={week.nextUrl} preserveScroll>
                    {t('roster.week.next')}
                    <ChevronRight aria-hidden className="size-4" />
                </Link>
            </Button>
        </nav>
    );
}

/** The roles nobody holds who can work: a seat whose doctor cannot work is empty. */
export function missingRoles(seats: ShiftSeat[]): ShiftSeat['role'][] {
    return (['supervisor', 'duty_doctor'] as const).filter(
        (role) => !seats.some((seat) => seat.role === role && !seat.cannotWork),
    );
}

/** Why the doctor of a seat cannot work, in words and with a mark. */
export function CannotWork({ why }: { why: SeatProblem | null | undefined }) {
    const { t } = useI18n();

    return why ? (
        <Badge tone="danger" icon={UserX}>
            {t(`roster.cannot_work.${why}`)}
        </Badge>
    ) : null;
}

/** What a shift lacks, until it is over. A published one without a duty doctor has nobody to call: red. */
export function MissingSeats({
    shift,
    lacks,
    isDraft = false,
}: {
    shift: ShiftFacts;
    lacks: ShiftSeat['role'][];
    isDraft?: boolean;
}) {
    const { t } = useI18n();
    const isOver = shift.status === 'closed' || shift.status === 'cancelled';

    return isOver || lacks.length === 0 ? null : (
        <div className="flex flex-wrap gap-2">
            {lacks.includes('supervisor') ? (
                <Badge tone="warning" icon={TriangleAlert}>
                    {t('roster.seats.no_supervisor')}
                </Badge>
            ) : null}
            {lacks.includes('duty_doctor') ? (
                <Badge
                    tone={isDraft ? 'warning' : 'danger'}
                    icon={TriangleAlert}
                >
                    {t('roster.seats.no_duty_doctor')}
                </Badge>
            ) : null}
        </div>
    );
}

/** What taking this doctor off means; on a published shift the last duty doctor is said out loud. */
export function TakeOffWords({
    seat,
    seats,
    isDraft = false,
}: {
    seat: ShiftSeat;
    seats: ShiftSeat[];
    isDraft?: boolean;
}) {
    const { t } = useI18n();
    const isLast =
        !isDraft &&
        seat.role === 'duty_doctor' &&
        !seat.cannotWork &&
        missingRoles(seats.filter((other) => other !== seat)).includes(
            'duty_doctor',
        );

    return (
        <>
            {isLast ? (
                <strong className="mb-2 block font-medium text-text-primary">
                    {t('roster.confirm.remove.last')}
                </strong>
            ) : null}
            {t('roster.confirm.remove.body')}
        </>
    );
}

/** The seats of a shift, the supervisor first. */
export function SeatList({
    seats,
    onRemove,
}: {
    seats: ShiftSeat[];
    onRemove: (seat: ShiftSeat) => void;
}) {
    const { t } = useI18n();

    return (
        <ul
            aria-label={t('roster.seats')}
            className="flex flex-col divide-y divide-border-default"
        >
            {seats.map((seat) => (
                <li
                    key={seat.memberId}
                    className="flex min-h-touch flex-wrap items-center gap-x-3 gap-y-1 py-1"
                >
                    <span className="min-w-0 flex-1 text-body break-words text-text-primary">
                        {seat.doctorName}
                    </span>
                    <CannotWork why={seat.cannotWork} />
                    <Badge
                        tone={
                            seat.role === 'supervisor' ? 'primary' : 'neutral'
                        }
                    >
                        {t(`roster.role.${seat.role}`)}
                    </Badge>
                    {seat.removeUrl === null ? null : (
                        <Button
                            variant="ghost"
                            size="sm"
                            icon={UserMinus}
                            aria-label={t('roster.action.remove_of', {
                                name: seat.doctorName,
                            })}
                            onClick={() => onRemove(seat)}
                        >
                            {t('roster.action.remove')}
                        </Button>
                    )}
                </li>
            ))}
        </ul>
    );
}
