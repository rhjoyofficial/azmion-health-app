// The board of the shift that runs (DC-19, plan-WP-19 decision 20). A duty doctor sees counts and whether an offer waits; the supervisor
// also who is there, who waits and with whom. It asks every ten seconds; the live line of the shift only makes it quicker.
import { Head, Link } from '@inertiajs/react';
import { CalendarClock, UsersRound } from 'lucide-react';
import { Suspense, lazy, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Badge } from '@/kit/display/badge';
import { FormWithReason } from '@/kit/duty/form-with-reason';
import { StaleNote } from '@/kit/duty/stale-note';
import { ALERT_PARTS, useFresh } from '@/kit/duty/use-fresh';
import { WaitingAlerts } from '@/kit/duty/waiting-alerts';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import { WithoutIt } from '@/kit/notices/without';
import type { BoardMember, DutyBoardPage, LineRow } from '@/types/queue-pages';

const LiveBoard = lazy(async () => ({
    default: (await import('@/kit/queue/live')).LiveBoard,
}));

const FRESH = [
    'shift',
    'serverNow',
    'counts',
    'hasOffer',
    'isSupervisor',
    'members',
    'rows',
    'hasMore',
    'lineUrl',
    ...ALERT_PARTS,
];
const COUNTS = ['waiting', 'offered', 'assigned', 'doctors'] as const;
const MEMBER_TONES = {
    available: 'success',
    busy: 'info',
    away: 'warning',
    off: 'neutral',
} as const;
const STATE_TONES = {
    waiting: 'neutral',
    offered: 'info',
    assigned: 'success',
} as const;

export default function DutyBoard(props: DutyBoardPage) {
    const { t } = useI18n();
    const format = useFormat();
    const fresh = useFresh(FRESH, false);
    const { shift, counts } = props;
    const title = t('duty_desk.board.title');

    return (
        <AuthWorkArea surface="console" title={title} activeKey="duty">
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-[900px] min-w-0 flex-col gap-6">
                {fresh.isStale ? <StaleNote onAsk={fresh.ask} /> : null}
                <WaitingAlerts />
                {shift === null ? (
                    <StateBlock
                        kind="empty"
                        icon={CalendarClock}
                        title={t('duty_desk.closed.title')}
                        message={t('duty_desk.closed.message')}
                        action={
                            <Button asChild variant="secondary">
                                <Link href="/console/shifts">
                                    {t('duty_desk.closed.shifts')}
                                </Link>
                            </Button>
                        }
                    />
                ) : (
                    <>
                        {props.hasOffer ? (
                            <Alert
                                tone="warning"
                                announce
                                title={t('duty_desk.board.has_offer')}
                            />
                        ) : null}
                        <AdminCard title={t('duty_desk.now.title')}>
                            <div className="flex flex-col gap-4">
                                <p className="text-body text-text-secondary">
                                    {t('duty_desk.board.intro')}
                                </p>
                                <dl
                                    aria-live="polite"
                                    className="flex flex-wrap gap-x-10 gap-y-4"
                                >
                                    {COUNTS.map((one) => (
                                        <div key={one}>
                                            <dt className="text-label text-text-secondary">
                                                {t(`duty_desk.board.${one}`)}
                                            </dt>
                                            <dd className="text-h1 text-text-primary tabular-nums">
                                                {format.number(counts[one])}
                                            </dd>
                                        </div>
                                    ))}
                                </dl>
                                <p className="text-body text-text-primary">
                                    {t('duty_desk.board.ends', {
                                        time: format.moment(shift.endsAt),
                                    })}
                                </p>
                                <div className="flex flex-wrap gap-3">
                                    <Button asChild variant="secondary">
                                        <Link href={props.deskUrl}>
                                            {t('duty_desk.board.to_desk')}
                                        </Link>
                                    </Button>
                                    {props.lineUrl === null ? null : (
                                        <Button asChild variant="secondary">
                                            <Link href={props.lineUrl}>
                                                {t('duty_desk.board.line')}
                                            </Link>
                                        </Button>
                                    )}
                                </div>
                            </div>
                        </AdminCard>
                        {props.isSupervisor ? (
                            <>
                                <Members members={props.members} />
                                <Patients {...props} />
                            </>
                        ) : null}
                        <WithoutIt>
                            <Suspense fallback={null}>
                                <LiveBoard
                                    shiftId={shift.id}
                                    onNews={fresh.news}
                                />
                            </Suspense>
                        </WithoutIt>
                    </>
                )}
            </div>
        </AuthWorkArea>
    );
}

function Members({ members }: { members: BoardMember[] }) {
    const { t } = useI18n();

    return (
        <AdminCard title={t('duty_desk.board.members')}>
            {members.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('duty_desk.board.nobody')}
                </p>
            ) : (
                <ul className="flex flex-col gap-3">
                    {members.map((one) => (
                        <li
                            key={one.id}
                            className="flex flex-wrap items-center justify-between gap-2"
                        >
                            <span className="text-body-strong wrap-anywhere text-text-primary">
                                {one.name}
                            </span>
                            <Badge tone={MEMBER_TONES[one.status]}>
                                {t(`duty_desk.board.member.${one.status}`)}
                            </Badge>
                        </li>
                    ))}
                </ul>
            )}
        </AdminCard>
    );
}

function Patients({
    rows,
    hasMore,
    lineUrl,
    reasonMin,
    reasonMax,
}: DutyBoardPage) {
    const { t } = useI18n();
    const [reading, setReading] = useState<string | null>(null);

    if (rows.length === 0) {
        return (
            <StateBlock
                kind="empty"
                icon={UsersRound}
                title={t('duty_desk.line.empty.title')}
                message={t('duty_desk.line.empty.message')}
            />
        );
    }

    return (
        <AdminCard title={t('duty_desk.board.patients')}>
            <ol className="flex flex-col gap-6">
                {rows.map((row) => (
                    <li key={row.entryId} className="flex flex-col gap-3">
                        <Patient
                            row={row}
                            onRead={
                                reading === row.entryId
                                    ? null
                                    : () => setReading(row.entryId)
                            }
                        />
                        {reading === row.entryId && row.formUrl !== null ? (
                            <FormWithReason
                                url={row.formUrl}
                                name={
                                    row.name ?? t('duty_desk.patient.nameless')
                                }
                                reasonMin={reasonMin}
                                reasonMax={reasonMax}
                                onClose={() => setReading(null)}
                            />
                        ) : null}
                    </li>
                ))}
            </ol>
            {hasMore && lineUrl !== null ? (
                <Button asChild variant="secondary" className="mt-6">
                    <Link href={lineUrl}>{t('duty_desk.now.line')}</Link>
                </Button>
            ) : null}
        </AdminCard>
    );
}

function Patient({
    row,
    onRead,
}: {
    row: LineRow;
    onRead: (() => void) | null;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const name = row.name ?? t('duty_desk.patient.nameless');

    return (
        <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="flex min-w-0 flex-col gap-1">
                <p className="text-body-strong wrap-anywhere text-text-primary">
                    {name}
                </p>
                <p className="text-body text-text-secondary">
                    {t(`duty_desk.patient.mode.${row.mode}`)},{' '}
                    {t('duty_desk.line.since', {
                        time: format.moment(row.enteredAt),
                    })}
                </p>
                {row.doctorName === null ? null : (
                    <p className="text-body text-text-primary">
                        {row.assignedAt === null
                            ? t('duty_desk.line.asked', {
                                  name: row.doctorName,
                              })
                            : t('duty_desk.line.with', {
                                  name: row.doctorName,
                                  time: format.moment(row.assignedAt),
                              })}
                    </p>
                )}
                <div className="flex flex-wrap gap-2">
                    <Badge tone={STATE_TONES[row.state]}>
                        {t(`duty_desk.line.state.${row.state}`)}
                    </Badge>
                    {row.needsPerson ? (
                        <Badge tone="danger">
                            {t('duty_desk.line.needs_person')}
                        </Badge>
                    ) : null}
                </div>
            </div>
            {row.formUrl === null || onRead === null ? null : (
                <Button
                    variant="secondary"
                    aria-label={t('duty_desk.line.of', {
                        action: t('duty_desk.form.read'),
                        name,
                    })}
                    onClick={onRead}
                >
                    {t('duty_desk.form.read')}
                </Button>
            )}
        </div>
    );
}
