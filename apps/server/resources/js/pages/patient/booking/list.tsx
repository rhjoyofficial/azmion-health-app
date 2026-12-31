// WB-22, PA-33 My consults (plan-WP-12, FR-BKG-02): the coming and the past consults of one person. The server says which are which,
// sorts and pages them; somebody the bookings were only shared with gets the same list without the group `own`.
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useId } from 'react';
import { useAccountList } from '@/kit/accounts/account-list';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Badge } from '@/kit/display/badge';
import { MoneyText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { Tabs } from '@/kit/forms/tabs';
import { formatDateTime, formatTime } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { useNextPage } from '@/lib/next-page';
import type {
    BookingListViewPage,
    BookingRow,
    BookingTab,
} from '@/types/booking-pages';
import { BookingBadge, DoctorLine, ModeText, When } from './parts';

export default function BookingList(props: BookingListViewPage) {
    const { t } = useI18n();
    const { url } = usePage();
    const nextPage = useNextPage();
    const list = useAccountList<BookingRow>('bookings', props.bookings);
    const title = t('booking_mine.list.title');

    const open = (tab: BookingTab) => {
        if (tab !== props.tab) {
            router.get(url.split('?')[0], { tab }, nextPage());
        }
    };

    const rows = list.failed ? (
        <StateBlock kind="error" onRetry={list.retry} />
    ) : list.rows.length === 0 ? (
        <StateBlock
            kind="empty"
            title={t(`booking_mine.list.empty.${props.tab}`)}
            message={
                props.bookUrl === null
                    ? ''
                    : t(`booking_mine.list.empty_hint.${props.tab}`)
            }
        />
    ) : (
        <ul
            aria-label={title}
            aria-busy={list.busy || undefined}
            className="flex flex-col gap-4"
        >
            {list.rows.map((row) => (
                <li key={row.booking.number}>
                    <ConsultCard row={row} isOver={props.tab === 'past'} />
                </li>
            ))}
        </ul>
    );

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="bookings"
            actingFor={
                props.barName === null ? null : (
                    <ActingForPersonBar name={props.barName} />
                )
            }
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                {props.bookUrl === null ? null : (
                    <Button asChild className={`${wrapButton} self-start`}>
                        <Link href={props.bookUrl}>
                            {t('booking_mine.list.book')}
                        </Link>
                    </Button>
                )}
                <ReferralsWait referrals={props.referrals} />
                <Tabs
                    label={title}
                    value={props.tab}
                    onChange={open}
                    tabs={(['upcoming', 'past'] as const).map((tab) => ({
                        value: tab,
                        label: t(`booking_mine.list.tab.${tab}`),
                        content: tab === props.tab ? rows : null,
                    }))}
                />
                {list.footer}
            </div>
        </AuthWorkArea>
    );
}

/** A doctor asked for another doctor. Once nothing waits any more, a plain way to the old ones stays. */
function ReferralsWait({
    referrals,
}: {
    referrals: BookingListViewPage['referrals'];
}) {
    const { t } = useI18n();

    if (referrals === null) {
        return null;
    }

    const way = (
        <Button
            asChild
            variant="secondary"
            className={`${wrapButton} self-start`}
        >
            <Link href={referrals.url}>{t('referrals.title')}</Link>
        </Button>
    );

    return referrals.waiting === 0 ? (
        way
    ) : (
        <Alert tone="info" title={t('referrals.waits_title')}>
            <div className="flex flex-col items-start gap-3">
                <p>{t('referrals.waits_body')}</p>
                {way}
            </div>
        </Alert>
    );
}

function ConsultCard({ row, isOver }: { row: BookingRow; isOver: boolean }) {
    const { t, digits } = useI18n();
    const { booking } = row;
    const whenId = useId();
    const payBy = row.own?.payBy ?? null;
    const checkedUntil = row.own?.checkedUntil ?? null;

    return (
        <AccountCard>
            <div className="flex flex-wrap items-center gap-2">
                <BookingBadge
                    status={booking.status}
                    isOver={isOver}
                    isMissedCall={row.own?.alertCallNotHeld ?? false}
                />
                <Badge tone="neutral">
                    {t(`booking.label.${booking.label}`)}
                </Badge>
            </div>
            <DoctorLine booking={booking} headingLevel={2} />
            {row.doctorCannotCome ? (
                <Alert
                    tone="warning"
                    title={t('booking_mine.doctor_out.title')}
                />
            ) : null}
            <div className="flex flex-col gap-1 text-body text-text-primary">
                {booking.startsAt === null ? null : (
                    <p id={whenId} className="text-body-strong">
                        <When from={booking.startsAt} to={booking.endsAt} />
                    </p>
                )}
                <p className="flex flex-wrap items-center gap-x-4 gap-y-1">
                    <ModeText mode={booking.mode} />
                    <MoneyText taka={booking.feeTaka} />
                </p>
                {payBy === null ? null : (
                    <p className="text-body-strong">
                        {t('booking_mine.list.pay_by', {
                            time: formatTime(payBy, { digits }),
                        })}
                    </p>
                )}
                {checkedUntil === null ? null : (
                    <p className="text-body-strong">
                        {t('booking_mine.list.checked', {
                            time: formatDateTime(checkedUntil, { digits }),
                        })}
                    </p>
                )}
            </div>
            <Button
                asChild
                variant={payBy === null ? 'secondary' : 'primary'}
                className={`${wrapButton} self-start`}
            >
                <Link
                    href={row.url}
                    aria-describedby={
                        booking.startsAt === null ? undefined : whenId
                    }
                >
                    {payBy === null
                        ? t('booking_mine.list.open')
                        : t('booking_mine.list.pay')}
                </Link>
            </Button>
        </AccountCard>
    );
}
