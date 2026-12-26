// What the list and the page of one booking share (AD-15, plan-WP-12 decisions 31 and 46): the state,
// the marks of the call list, whom to call on which number, and the "called" button. Every mark is an
// icon with words, never a colour alone.
import { router } from '@inertiajs/react';
import {
    CalendarClock,
    CircleCheck,
    LockKeyhole,
    Phone,
    PhoneCall,
    UserX,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { keepUnlessStale } from '@/kit/data/stale-write';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useFocusOnNews } from '@/kit/booking/news-focus';
import { Alert } from '@/kit/feedback/alert';
import { toast } from '@/kit/feedback/toast';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { keepPage } from '@/lib/keeps-page';
import { useNextPage } from '@/lib/next-page';
import type {
    ActedBy,
    BookingStatus,
    OfficeBookingRow,
} from '@/types/booking-pages';

const tones: Record<BookingStatus, BadgeTone> = {
    pending_payment: 'warning',
    confirmed: 'success',
    in_queue: 'info',
    assigned: 'info',
    in_call: 'info',
    completed: 'neutral',
    cancelled: 'neutral',
    rescheduled: 'info',
    no_show_patient: 'warning',
    no_show_doctor: 'danger',
    expired: 'neutral',
};

export function BookingStatusBadge({ status }: { status: BookingStatus }) {
    const { t } = useI18n();

    return <Badge tone={tones[status]}>{t(`booking.status.${status}`)}</Badge>;
}

type Mark = { key: string; tone: BadgeTone; icon: LucideIcon; body?: string };

function marksOf(row: OfficeBookingRow): Mark[] {
    const marks: (Mark | false)[] = [
        row.doctorCannotCome && {
            key: 'cannot_come',
            tone: 'danger',
            icon: UserX,
        },
        row.standsAgain && {
            key: 'stands_again',
            tone: 'success',
            icon: CircleCheck,
            body: 'stands_again_body',
        },
        row.planChanged && {
            key: 'plan_changed',
            tone: 'info',
            icon: CalendarClock,
            body: 'plan_changed_body',
        },
        row.doctorLocked && {
            key: 'doctor_locked',
            tone: 'warning',
            icon: LockKeyhole,
            body: 'doctor_locked_body',
        },
    ];

    return marks.filter((mark): mark is Mark => mark !== false);
}

/** The state and the marks, then a sentence for each mark that asks something of the reader. */
export function BookingMarks({ row }: { row: OfficeBookingRow }) {
    const { t } = useI18n();
    const marks = marksOf(row);

    return (
        <div className="flex flex-col gap-2">
            <div className="flex flex-wrap items-center gap-2">
                <BookingStatusBadge status={row.status} />
                {marks.map((mark) => (
                    <Badge key={mark.key} tone={mark.tone} icon={mark.icon}>
                        {t(`booking_office.mark.${mark.key}`)}
                    </Badge>
                ))}
            </div>
            {marks.map((mark) =>
                mark.body === undefined ? null : (
                    <p key={mark.key} className="text-body text-text-secondary">
                        {t(`booking_office.mark.${mark.body}`)}
                    </p>
                ),
            )}
        </div>
    );
}

export function useActedByWords(): (by: ActedBy) => string {
    const { t } = useI18n();

    return ({ who, name }) => {
        if (name === null || name === '') {
            return t(`booking_office.by.${who}`);
        }

        return who === 'helper'
            ? t('booking_office.by.helper_named', { name })
            : name;
    };
}

/**
 * A dead line, or an answer that never came, said in words: the buttons only wake up again. The write may
 * have arrived all the same; the server takes a second press for the first.
 */
export function useDeadLineToast(): void {
    const { t } = useI18n();

    useEffect(
        () =>
            router.on('networkError', (event) => {
                event.preventDefault();
                toast.error(t('booking_office.line_dead'));
            }),
        [t],
    );
}

export type OfficeFailure = 'server_failed' | 'line_dead';

/** Why nothing happened, where the person pressed, until the next press (a message beside the page goes away by itself). */
export function FailureLine({ failure }: { failure: OfficeFailure | null }) {
    const { t } = useI18n();
    const box = useFocusOnNews(failure);

    return failure === null ? null : (
        <div ref={box} tabIndex={-1} className="outline-none">
            <Alert
                tone="danger"
                announce
                title={t(`booking_office.${failure}`)}
            />
        </div>
    );
}

/** One fact with its name: a row of a definition list. */
export function Fact({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div className="flex min-w-0 flex-col">
            <dt className="text-caption-regular text-text-secondary">
                {label}
            </dt>
            <dd className="text-body wrap-anywhere text-text-primary">
                {children}
            </dd>
        </div>
    );
}

/**
 * Whom to call. In full it is a link that calls, with whose number it is and whom to ask for; masked
 * it is plain text and names nobody.
 */
export function WhoToCall({ row }: { row: OfficeBookingRow }) {
    const { t } = useI18n();

    if (row.phone === null) {
        return (
            <p className="text-body text-text-secondary">
                {t('booking_office.row.no_phone')}
            </p>
        );
    }

    if (row.phoneOf === null) {
        return (
            <p className="flex items-center gap-2 text-body text-text-secondary">
                <Phone aria-hidden className="size-4 shrink-0" />
                <span className="sr-only">
                    {t('booking_office.row.phone')}{' '}
                </span>
                {row.phone}
            </p>
        );
    }

    return (
        <div className="flex flex-col gap-1">
            <a
                href={`tel:${row.phone}`}
                className="inline-flex min-h-touch items-center gap-2 self-start text-body-strong text-text-link underline underline-offset-4"
            >
                <PhoneCall aria-hidden className="size-5 shrink-0" />
                {t('booking_office.phone.call', { phone: row.phone })}
            </a>
            <p className="text-body text-text-secondary">
                {[
                    row.phoneName === null || row.phoneName === ''
                        ? null
                        : t('booking_office.phone.ask_for', {
                              name: row.phoneName,
                          }),
                    t(`booking_office.phone.of.${row.phoneOf}`),
                ]
                    .filter((line) => line !== null)
                    .join(' ')}
            </p>
        </div>
    );
}

/**
 * "I have called", or who did and when. The server keeps the first call, so a second press and a
 * colleague do no harm; the button waits for its answer all the same.
 */
export function CallNote({
    row,
    headers,
    onCalled,
}: {
    row: OfficeBookingRow;
    /** The search of the list: the page that comes back must be the same list. */
    headers?: Record<string, string>;
    onCalled?: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const nextPage = useNextPage();
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<OfficeFailure | null>(null);

    if (row.calledAt !== null) {
        const at = format.dateTime(row.calledAt);

        return (
            <p className="text-body text-text-primary">
                {row.calledByName === null
                    ? t('booking_office.called.at', { at })
                    : t('booking_office.called.at_by', {
                          at,
                          name: row.calledByName,
                      })}
            </p>
        );
    }

    const { calledUrl } = row;

    if (calledUrl === null) {
        return null;
    }

    return (
        <>
            <FailureLine failure={failure} />
            <Button
                className="self-start max-sm:self-stretch"
                loading={busy}
                aria-label={t('booking_office.called.press_for', {
                    number: row.number,
                })}
                onClick={() =>
                    router.post(
                        calledUrl,
                        {},
                        nextPage(
                            keepPage(
                                {
                                    headers,
                                    preserveState: keepUnlessStale,
                                    onStart: () => {
                                        setBusy(true);
                                        setFailure(null);
                                    },
                                    onFinish: () => setBusy(false),
                                    onSuccess: () => onCalled?.(),
                                    onNetworkError: () => {
                                        setFailure('line_dead');

                                        return false;
                                    },
                                },
                                () => setFailure('server_failed'),
                            ),
                        ),
                    )
                }
            >
                {t('booking_office.called.press')}
            </Button>
        </>
    );
}
