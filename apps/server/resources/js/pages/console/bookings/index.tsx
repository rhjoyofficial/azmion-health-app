// The doctor's own bookings of one day, soonest first (plan-WP-12 decision 6). No frame of it is drawn,
// so it is built from the kit. A card says whom the doctor will see, when, and whether something was
// written or said; what it was stands only on the page of that patient. A doctor who is not approved now
// reads why the page is empty.
import { Head, Link, router } from '@inertiajs/react';
import { CalendarDays, FileText, Lock, Mic } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Badge } from '@/kit/display/badge';
import { addDays, dhakaDay } from '@/kit/doctors/shift-parts';
import { StateBlock } from '@/kit/feedback/state-block';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { useChoice } from '@/lib/choice';
import { useNextPage } from '@/lib/next-page';
import type {
    ConsoleBookingRow,
    ConsoleBookingsPage,
} from '@/types/booking-pages';
import { useVisitWords } from './parts';

const LIST = '/console/bookings';
const ALLOWED = { filters: [], sorts: [] } as const;

export default function ConsoleBookings(props: ConsoleBookingsPage) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="console"
            title={t('booking_office.own.title')}
            activeKey="bookings"
        >
            <Head title={t('booking_office.own.title')} />
            {props.isApproved ? (
                <DayOfPatients {...props} />
            ) : (
                <StateBlock
                    kind="empty"
                    icon={Lock}
                    title={t('booking_office.own.closed.title')}
                    message={t('booking_office.own.closed.message', {
                        phone: props.officePhone ?? '',
                    })}
                />
            )}
        </AuthWorkArea>
    );
}

function DayOfPatients({ day, bookings }: ConsoleBookingsPage) {
    const { t } = useI18n();
    const format = useFormat();
    const nextPage = useNextPage();
    const [today] = useState(() => dhakaDay(new Date().toISOString()));
    const list = useCursorList('bookings', bookings, ALLOWED);
    const { choice, isAsking, ask } = useChoice(day);
    const go = (next: string) =>
        router.get(
            LIST,
            { day: next },
            nextPage(ask(next, { preserveState: true })),
        );

    return (
        <div className="mx-auto flex w-full max-w-[900px] flex-col gap-6">
            <div className="flex flex-wrap items-end gap-3">
                <FormField
                    label={t('booking_office.filter.day')}
                    className="min-w-0 basis-48 max-sm:w-full max-sm:basis-full"
                >
                    {(control) => (
                        <DateInput
                            {...control}
                            key={choice}
                            defaultValue={choice}
                            today={today}
                            onValueChange={({ value }) => {
                                if (value !== null && value !== choice) {
                                    go(value);
                                }
                            }}
                        />
                    )}
                </FormField>
                <div className="flex flex-wrap gap-2">
                    <Button
                        variant="secondary"
                        onClick={() => go(addDays(choice, -1))}
                    >
                        {t('booking_office.filter.previous')}
                    </Button>
                    <Button
                        variant="secondary"
                        onClick={() => go(addDays(choice, 1))}
                    >
                        {t('booking_office.filter.next')}
                    </Button>
                </div>
            </div>
            <section className="flex flex-col gap-3">
                <h2 aria-live="polite" className="text-h2 text-text-primary">
                    {t('booking_office.own.day', {
                        day: format.date(`${day}T00:00:00+06:00`),
                    })}
                </h2>
                {list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={CalendarDays}
                        title={t('booking_office.own.empty.title')}
                        // Nobody can book a day that is over, so nothing is promised there.
                        message={
                            day < today
                                ? ''
                                : t('booking_office.own.empty.message')
                        }
                    />
                ) : (
                    <ul className="flex flex-col gap-3">
                        {list.rows.map((row) => (
                            <li key={`${row.startsAt}-${row.patientName}`}>
                                <VisitCard row={row} />
                            </li>
                        ))}
                    </ul>
                )}
                {list.hasMore ? (
                    <LoadMore
                        onClick={list.loadMore}
                        loading={list.loadingMore || isAsking}
                        failed={list.moreFailed}
                    />
                ) : null}
            </section>
        </div>
    );
}

function VisitCard({ row }: { row: ConsoleBookingRow }) {
    const { t } = useI18n();
    const words = useVisitWords();
    const name = words.name(row);
    const time = words.time(row);

    return (
        <article className="flex flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
            <div className="flex flex-col gap-1">
                <p className="text-body-strong text-text-primary">{time}</p>
                <h3 className="text-h3 wrap-anywhere text-text-primary">
                    {row.url === null ? (
                        name
                    ) : (
                        <Link
                            href={row.url}
                            aria-label={t('booking_office.own.open', {
                                name,
                                time,
                            })}
                            className="text-h3 inline-flex min-h-touch items-center text-text-link underline-offset-4 hover:underline"
                        >
                            {name}
                        </Link>
                    )}
                </h3>
                <p className="text-body text-text-primary">
                    {words.person(row)}
                </p>
                <p className="text-body text-text-secondary">
                    {words.kind(row)}
                </p>
            </div>
            <div className="flex flex-wrap gap-2">
                <Badge tone="neutral">
                    {t(`booking.status.${row.status}`)}
                </Badge>
                {row.hasForm ? (
                    <Badge tone="info" icon={FileText}>
                        {t('booking_office.own.has_form')}
                    </Badge>
                ) : null}
                {row.hasVoice ? (
                    <Badge tone="info" icon={Mic}>
                        {t('booking_office.own.has_voice')}
                    </Badge>
                ) : null}
                {row.waitsForYes ? (
                    <Badge tone="warning" icon={Lock}>
                        {t('booking_office.own.waits')}
                    </Badge>
                ) : row.hasForm || row.hasVoice ? null : (
                    <Badge tone="neutral">
                        {t('booking_office.own.nothing_sent')}
                    </Badge>
                )}
            </div>
            {row.waitsForYes ? (
                <p className="text-body text-text-secondary">
                    {t('booking_office.own.waits_body')}
                </p>
            ) : null}
            {row.asksAloud ? (
                <p className="text-body text-text-primary">
                    {t('booking_office.own.waits_ask')}
                </p>
            ) : null}
            {row.cannotComeUrl === null ? null : (
                <Button
                    asChild
                    variant="secondary"
                    className="self-start max-sm:self-stretch"
                >
                    <Link
                        href={row.cannotComeUrl}
                        aria-label={t('booking_office.own.cannot_come_for', {
                            name,
                            time,
                        })}
                    >
                        {t('booking_office.own.cannot_come')}
                    </Link>
                </Button>
            )}
        </article>
    );
}
