// The home of the console (DC-04, plan-WP-19 decision 1, FR-DPT-01): the day of the doctor on one page. It asks the server every ten
// seconds and at once when somebody comes back to it; the live line of the duty only makes that quicker. No health word stands here:
// what a patient wrote is behind the link, where the opening is written down.
import { Head, Link } from '@inertiajs/react';
import { CalendarDays, CircleUser, Lock } from 'lucide-react';
import { Suspense, lazy } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Badge } from '@/kit/display/badge';
import { StaleNote } from '@/kit/duty/stale-note';
import { ALERT_PARTS, useFresh } from '@/kit/duty/use-fresh';
import { WaitingAlerts } from '@/kit/duty/waiting-alerts';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-card';
import { WithoutIt } from '@/kit/notices/without';
import type { ConsoleHomePageProps } from '@/types/auth-pages';
import type { WorkDay, WorkDayRow } from '@/types/work-pages';
import { useVisitWords } from './bookings/parts';

const LiveOffers = lazy(async () => ({
    default: (await import('@/kit/queue/live')).LiveOffers,
}));

/** Where a consult stands, as this page says it; the others say it by their booking. */
const STAGES = ['waiting', 'in_progress', 'interrupted', 'ended', 'closed'];

export default function ConsoleHome({ day }: ConsoleHomePageProps) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="console"
            title={t('console_day.title')}
            activeKey="home"
        >
            <Head title={t('console_day.title')} />
            {day === null ? (
                <StateBlock
                    kind="empty"
                    icon={CircleUser}
                    title={t('auth.home.signed_in')}
                    message={t('console_day.none')}
                />
            ) : day.isApproved ? (
                <Day day={day} />
            ) : (
                <StateBlock
                    kind="empty"
                    icon={CircleUser}
                    title={t('booking_office.own.closed.title')}
                    message={t('console_day.closed.message')}
                    action={
                        <Button asChild variant="secondary">
                            <Link href="/console/application">
                                {t('console_day.closed.action')}
                            </Link>
                        </Button>
                    }
                />
            )}
        </AuthWorkArea>
    );
}

const FRESH = ['day', ...ALERT_PARTS];

function Day({ day }: { day: WorkDay }) {
    const { t } = useI18n();
    const format = useFormat();
    const fresh = useFresh(FRESH, false);
    const { duty, unsigned, today } = day;

    return (
        <div className="mx-auto flex w-full max-w-[900px] min-w-0 flex-col gap-6">
            {fresh.isStale ? <StaleNote onAsk={fresh.ask} /> : null}
            <WaitingAlerts />
            {duty === null ? null : (
                <>
                    <Alert
                        tone="info"
                        title={t('console_day.duty.title', {
                            time: format.moment(duty.endsAt),
                        })}
                    >
                        <Button asChild variant="secondary">
                            <Link href={duty.url}>
                                {t('console_day.duty.open')}
                            </Link>
                        </Button>
                    </Alert>
                    <WithoutIt>
                        <Suspense fallback={null}>
                            <LiveOffers
                                doctorId={day.doctorId}
                                onNews={fresh.news}
                            />
                        </Suspense>
                    </WithoutIt>
                </>
            )}
            {day.chats === 0 ? null : (
                <Alert tone="info" title={t('console_day.chats.title')}>
                    <Button asChild variant="secondary">
                        <Link href="/console/chats">
                            {t('console_day.chats.open', { count: day.chats })}
                        </Link>
                    </Button>
                </Alert>
            )}
            {unsigned.rows.length === 0 ? null : <Unsigned block={unsigned} />}
            <Today day={day.day} now={day.serverNow} block={today} />
        </div>
    );
}

function Unsigned({ block }: { block: WorkDay['unsigned'] }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <AdminCard
            title={t('console_day.unsigned.title')}
            description={t('console_day.unsigned.hint')}
        >
            <ul className="flex flex-col gap-4">
                {block.rows.map((row) => {
                    const name =
                        row.patientName ?? t('booking_office.row.nameless');

                    return (
                        <li
                            key={row.workUrl}
                            className="flex flex-wrap items-center justify-between gap-3 border-b border-border-default pb-4 last:border-b-0 last:pb-0"
                        >
                            <div className="min-w-0">
                                <p className="text-body-strong wrap-anywhere text-text-primary">
                                    {name}
                                </p>
                                <p className="text-label text-text-secondary">
                                    {t('console_day.unsigned.ended', {
                                        time: format.dateTime(row.endedAt),
                                    })}
                                </p>
                            </div>
                            {/* The workspace allows camera and microphone: a load of its own. */}
                            <Button asChild>
                                <a
                                    href={row.workUrl}
                                    aria-label={t(
                                        'console_day.unsigned.finish_one',
                                        { name },
                                    )}
                                >
                                    {t('console_day.unsigned.finish')}
                                </a>
                            </Button>
                        </li>
                    );
                })}
            </ul>
            {block.hasMore ? (
                <p className="text-body text-text-secondary">
                    {t('console_day.unsigned.more')}
                </p>
            ) : null}
        </AdminCard>
    );
}

function Today({
    day,
    now,
    block,
}: {
    day: string;
    now: string;
    block: WorkDay['today'];
}) {
    const { t } = useI18n();
    // The first whose time is not over and whose consult is not: who comes now.
    const next = block.rows.find(
        (row) =>
            Date.parse(row.endsAt) > Date.parse(now) &&
            row.consultStatus !== 'ended' &&
            row.consultStatus !== 'closed',
    );

    return (
        <section className="flex min-w-0 flex-col gap-3">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('console_day.today.title')}
                </h2>
                <Link
                    href="/console/bookings"
                    className="inline-flex min-h-touch items-center text-label text-text-link underline-offset-4 hover:underline"
                >
                    {t('console_day.today.other_days')}
                </Link>
            </div>
            {block.rows.length === 0 ? (
                <StateBlock
                    kind="empty"
                    icon={CalendarDays}
                    title={t('booking_office.own.empty.title')}
                    message={t('booking_office.own.empty.message')}
                />
            ) : (
                <ul className="flex flex-col gap-3">
                    {block.rows.map((row) => (
                        <li key={row.url ?? row.startsAt}>
                            <Visit row={row} isNext={row === next} />
                        </li>
                    ))}
                </ul>
            )}
            {block.hasMore ? (
                <Button asChild variant="secondary" className="self-start">
                    <Link href={`/console/bookings?day=${day}`}>
                        {t('console_day.today.all')}
                    </Link>
                </Button>
            ) : null}
        </section>
    );
}

function Visit({ row, isNext }: { row: WorkDayRow; isNext: boolean }) {
    const { t } = useI18n();
    const words = useVisitWords();
    const name = words.name(row);
    const time = words.time(row);

    return (
        <article className="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
            <div className="flex min-w-0 flex-col gap-1">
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
                            className="inline-flex min-h-touch items-center text-text-link underline-offset-4 hover:underline"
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
                <div className="flex flex-wrap gap-2 pt-1">
                    {isNext ? (
                        <Badge tone="info">{t('console_day.today.next')}</Badge>
                    ) : null}
                    <Badge tone="neutral">
                        {row.consultStatus !== null &&
                        STAGES.includes(row.consultStatus)
                            ? t(`console_day.stage.${row.consultStatus}`)
                            : t(`booking.status.${row.status}`)}
                    </Badge>
                    {row.waitsForYes ? (
                        <Badge tone="warning" icon={Lock}>
                            {t('booking_office.own.waits')}
                        </Badge>
                    ) : null}
                </div>
            </div>
            {row.workUrl === null ? null : (
                <Button asChild variant={isNext ? 'primary' : 'secondary'}>
                    <a
                        href={row.workUrl}
                        aria-label={t('console_day.today.work_one', {
                            name,
                            time,
                        })}
                    >
                        {t('console_day.today.work')}
                    </a>
                </Button>
            )}
        </article>
    );
}
