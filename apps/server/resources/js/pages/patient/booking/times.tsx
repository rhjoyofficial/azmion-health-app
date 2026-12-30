// PA-26 and WB-19: one doctor, one day, one time, video or audio, and the price that goes with it. The
// server says which times can be sold now and what each costs; this page only sends back what it showed,
// so a time that went to somebody else or a price that changed is told in words and nothing is booked.
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import {
    AccountCard,
    useIntoView,
    wrapButton,
} from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DangerLine, HelpInWindow } from '@/kit/booking/help-now';
import { useAnswerAtTop } from '@/kit/booking/news-focus';
import { SlotPicker } from '@/kit/booking/slot-picker';
import { useBookingVisit } from '@/kit/booking/use-booking-visit';
import { DoctorCard } from '@/kit/display/doctor-card';
import { Alert } from '@/kit/feedback/alert';
import { RadioGroup } from '@/kit/forms/radio-group';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { useNextPage } from '@/lib/next-page';
import type { BookingMode, BookingTimesPage } from '@/types/booking-pages';

/** The refusals that are put right on the first page: the danger questions, the area, the terms. */
const firstPageErrors = ['dangerCheck', 'area', 'form'] as const;

export default function BookingTimes({
    barName,
    doctor,
    day,
    days,
    times,
    holdMinutes,
    ownDoctor,
    referral,
    bookUrl,
    dangerCheckId,
    bookingsUrl,
    startUrl,
    doctorsUrl,
    emergencyUrl,
}: BookingTimesPage) {
    const { t } = useI18n();
    const format = useFormat();
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const dayVisit = useBookingVisit();
    const booking = useBookingVisit();
    const nextPage = useNextPage();
    const [slotId, setSlotId] = useState<string | null>(null);
    const [mode, setMode] = useState<BookingMode | null>(null);
    // A time that is no longer on the list is no longer chosen, and neither is a type it has not got.
    const slot = times.find((time) => time.id === slotId) ?? null;
    const chosenMode =
        slot === null
            ? null
            : slot.modes.length === 1
              ? slot.modes[0]
              : mode !== null && slot.modes.includes(mode)
                ? mode
                : null;
    const price =
        slot === null || chosenMode === null ? null : slot.prices[chosenMode];
    const refusal = firstPageErrors
        .map((field) => errors[field])
        .find((words) => words !== undefined);
    const news = refusal ?? errors.unpaid ?? errors.fee ?? booking.failure;
    const top = useIntoView(news);

    // A time that is gone is told by the list of times (SlotPicker).
    useAnswerAtTop(top, booking.busy, Boolean(news));

    const showDay = (next: string) => {
        if (booking.busy) {
            return;
        }

        router.get(
            window.location.pathname,
            { day: next },
            nextPage(
                dayVisit.options({
                    only: [
                        'day',
                        'days',
                        'times',
                        'referral',
                        'bookUrl',
                        'dangerCheckId',
                    ],
                    preserveState: true,
                    replace: true,
                    onSuccess: () => setSlotId(null),
                }),
            ),
        );
    };

    const book = () => {
        if (
            bookUrl === null ||
            slot === null ||
            chosenMode === null ||
            price === null ||
            booking.busy
        ) {
            return;
        }

        router.post(
            bookUrl,
            {
                slot_id: slot.id,
                mode: chosenMode,
                fee_shown_taka: price,
                danger_check_id: dangerCheckId,
            },
            nextPage(booking.options({ preserveState: true })),
        );
    };

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('booking_find.times.title')}
            activeKey="book"
            actingFor={
                barName === null ? null : <ActingForPersonBar name={barName} />
            }
            sessionWindow={<HelpInWindow />}
        >
            <Head title={t('booking_find.times.title')} />
            <div className="flex w-full max-w-4xl min-w-0 flex-col gap-4">
                <DangerLine emergencyUrl={emergencyUrl} />
                <DoctorCard
                    doctor={doctor}
                    headingLevel={2}
                    actions={
                        <Button
                            asChild
                            variant="secondary"
                            className={wrapButton}
                        >
                            <Link href={doctorsUrl}>
                                {t('booking_find.times.to_doctors')}
                            </Link>
                        </Button>
                    }
                />
                <div
                    ref={top}
                    role="alert"
                    tabIndex={-1}
                    className="flex scroll-mt-28 flex-col gap-4 outline-none empty:hidden"
                >
                    {refusal ? (
                        <Alert tone="danger" title={refusal}>
                            <Button
                                asChild
                                variant="secondary"
                                className={wrapButton}
                            >
                                <Link href={startUrl}>
                                    {t('booking_find.times.to_start')}
                                </Link>
                            </Button>
                        </Alert>
                    ) : null}
                    {errors.unpaid ? (
                        <Alert tone="danger" title={errors.unpaid}>
                            <Button
                                asChild
                                variant="secondary"
                                className={wrapButton}
                            >
                                <Link href={bookingsUrl}>
                                    {t('booking_mine.list.title')}
                                </Link>
                            </Button>
                        </Alert>
                    ) : null}
                    {errors.fee ? (
                        <Alert tone="warning" title={errors.fee} />
                    ) : null}
                    {booking.failure === null ? null : (
                        <Alert
                            tone={
                                booking.failure === 'limit'
                                    ? 'danger'
                                    : 'warning'
                            }
                            title={t(
                                booking.failure === 'limit'
                                    ? 'booking_find.start.failed_limit'
                                    : booking.failure === 'line'
                                      ? 'booking_find.times.failed_line'
                                      : 'booking_find.times.failed',
                            )}
                        />
                    )}
                </div>
                {ownDoctor === null ? null : (
                    <Alert tone="warning" title={ownDoctor} />
                )}
                {referral === null ? null : (
                    <Alert
                        tone="info"
                        title={t(`referrals.note.${referral.kind}`, {
                            doctor: referral.from ?? t('referrals.nameless'),
                        })}
                    />
                )}
                {bookUrl === null && ownDoctor === null && !refusal ? (
                    <Alert
                        tone="warning"
                        title={t('booking_find.times.not_yet_title')}
                    >
                        <div className="flex flex-col items-start gap-3">
                            <p>{t('booking_find.times.not_yet_body')}</p>
                            <Button asChild className={wrapButton}>
                                <Link href={startUrl}>
                                    {t('booking_find.times.to_start')}
                                </Link>
                            </Button>
                        </div>
                    </Alert>
                ) : null}
                {ownDoctor === null ? (
                    <AccountCard>
                        <SlotPicker
                            day={day}
                            days={days}
                            times={times}
                            value={slot?.id ?? null}
                            onDay={showDay}
                            onPick={setSlotId}
                            disabled={dayVisit.busy || booking.busy}
                            error={errors.slot}
                        />
                        <p role="status" className="sr-only">
                            {dayVisit.busy
                                ? t('booking_find.times.loading')
                                : null}
                        </p>
                        {dayVisit.failure === null ? null : (
                            <Alert
                                tone="danger"
                                announce
                                title={t('booking_find.times.day_failed')}
                            />
                        )}
                        {slot === null ? null : (
                            <RadioGroup<BookingMode>
                                label={t('booking_find.times.mode')}
                                value={chosenMode}
                                onChange={setMode}
                                disabled={booking.busy}
                                options={slot.modes.map((one) => ({
                                    value: one,
                                    label: t('booking_find.times.mode_price', {
                                        mode: t(`booking.mode.${one}`),
                                        price: format.money(
                                            slot.prices[one] ?? 0,
                                        ),
                                    }),
                                }))}
                            />
                        )}
                        {bookUrl === null || times.length === 0 ? null : (
                            <div className="flex flex-col gap-2">
                                <p
                                    role="status"
                                    className="text-body text-text-primary"
                                >
                                    {slot === null
                                        ? t('booking_find.times.pick_first')
                                        : chosenMode === null || price === null
                                          ? t('booking_find.times.pick_mode')
                                          : `${t('booking_find.times.your_choice')}: ${format.dateTime(slot.startsAt)}, ${t(`booking.mode.${chosenMode}`)}, ${format.money(price)}`}
                                </p>
                                <Button
                                    block
                                    className={wrapButton}
                                    disabled={price === null || dayVisit.busy}
                                    loading={booking.busy}
                                    onClick={book}
                                >
                                    {t('booking_find.times.book')}
                                </Button>
                                <p className="text-caption text-text-secondary">
                                    {t('booking_find.times.hold', {
                                        n: format.number(holdMinutes),
                                    })}
                                </p>
                            </div>
                        )}
                    </AccountCard>
                ) : null}
            </div>
        </AuthWorkArea>
    );
}
