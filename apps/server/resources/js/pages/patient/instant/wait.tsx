// The page that waits for a doctor (plan-WP-12 decisions 35, 38 to 40): the place, the minutes, and until when the money is safe; then
// the doctor with degree and BMDC number. It says only what the server said last, and it says when the server did not answer. Whoever
// leaves reads before the button what comes back.
import { Head, Link, router, usePage } from '@inertiajs/react';
import { CircleCheck, Hourglass, Info } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { CancelDialog, CancelWords } from '@/kit/booking/cancel-dialog';
import { DangerLine, Helplines, HelpInWindow } from '@/kit/booking/help-now';
import { useBookingVisit } from '@/kit/booking/use-booking-visit';
import { Avatar } from '@/kit/display/avatar';
import { Alert } from '@/kit/feedback/alert';
import { WithoutIt } from '@/kit/notices/without';
import { useFormat, useLowData } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { useAskAgain } from '@/kit/queue/use-ask-again';
import { useNextPage } from '@/lib/next-page';
import type { CancelOffer, RefundTo } from '@/types/booking-pages';
import type { InstantWaitPage, QueueDoctor } from '@/types/queue-pages';

const LiveBooking = lazy(() =>
    import('@/kit/queue/live').then((live) => ({ default: live.LiveBooking })),
);

/** What can change while somebody waits. */
const PARTS = [
    'serverNow',
    'state',
    'ahead',
    'waitMinutes',
    'waitUntil',
    'doctor',
    'callUrl',
    'callClosed',
    'leave',
];

const icons = { waiting: Hourglass, assigned: CircleCheck, ended: Info };

function Waiting({ page }: { page: InstantWaitPage }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <>
            <p className="text-body text-text-primary">
                {page.ahead === 0
                    ? t('queue.wait.you_are_next')
                    : t('queue.wait.ahead', { count: page.ahead ?? 0 })}
            </p>
            <p className="text-body text-text-primary">
                {page.waitMinutes === null
                    ? t('queue.wait.no_doctor')
                    : t('queue.wait.minutes', { minutes: page.waitMinutes })}
            </p>
            {page.waitUntil === null ? null : (
                <p className="text-body text-text-secondary">
                    {t('queue.wait.until', {
                        time: format.moment(page.waitUntil),
                    })}
                </p>
            )}
        </>
    );
}

function Doctor({ doctor }: { doctor: QueueDoctor }) {
    const { t } = useI18n();
    const lowData = useLowData();

    return (
        <div className="flex min-w-0 items-start gap-3">
            <Avatar
                name={doctor.name}
                src={lowData ? undefined : (doctor.photoUrl ?? undefined)}
                size="l"
            />
            <div className="flex min-w-0 flex-col gap-1">
                <p className="text-h2 break-words text-text-primary">
                    {doctor.name}
                </p>
                {doctor.degrees === null ? null : (
                    <p className="text-body break-words text-text-primary">
                        {doctor.degrees}
                    </p>
                )}
                <p className="text-body text-text-secondary">
                    {t('queue.wait.bmdc', { number: doctor.bmdcNumber })}
                </p>
            </div>
        </div>
    );
}

function Leave({
    offer,
    feeTaka,
    visit,
}: {
    offer: CancelOffer;
    feeTaka: number;
    visit: ReturnType<typeof useBookingVisit>;
}) {
    const { t } = useI18n();
    const nextPage = useNextPage();
    const [isOpen, setIsOpen] = useState(false);
    const send = (refundTo: RefundTo | null) => {
        if (!visit.busy) {
            router.visit(
                offer.url,
                nextPage(
                    visit.options({
                        method: 'delete',
                        data: {
                            share_bp: offer.shareBp,
                            ...(refundTo === null
                                ? {}
                                : { refund_to: refundTo }),
                        },
                        preserveState: true,
                        onFinish: () => setIsOpen(false),
                    }),
                ),
            );
        }
    };

    return (
        <AccountCard title={t('queue.leave.title')}>
            <p className="text-body text-text-primary">
                <CancelWords offer={offer} feeTaka={feeTaka} />
            </p>
            <Button
                variant="secondary"
                className={`${wrapButton} self-start`}
                disabled={visit.busy}
                onClick={() => setIsOpen(true)}
            >
                {t('queue.leave.open')}
            </Button>
            <CancelDialog
                offer={offer}
                feeTaka={feeTaka}
                open={isOpen}
                onOpenChange={setIsOpen}
                busy={visit.busy}
                onConfirm={send}
                words={{
                    ask: t('queue.leave.ask'),
                    final: t('queue.leave.final'),
                    confirm: t('queue.leave.confirm'),
                    keep: t('queue.leave.keep'),
                }}
            />
        </AccountCard>
    );
}

export default function InstantWait(page: InstantWaitPage) {
    const { t } = useI18n();
    const { props } = usePage();
    const visit = useBookingVisit();
    const { state } = page;
    const isOver = state === 'ended';
    const { isLost, news } = useAskAgain(PARTS, !isOver && !visit.busy);
    const refused = Object.values(
        (props.errors ?? {}) as Record<string, string | undefined>,
    ).find(Boolean);

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('queue.wait.title')}
            activeKey="bookings"
            actingFor={
                page.barName === null ? null : (
                    <ActingForPersonBar name={page.barName} />
                )
            }
            sessionWindow={<HelpInWindow lines={page.help.helplines} />}
        >
            {/* Somebody who looks at another window reads the news in its title. */}
            <Head
                title={t(
                    state === 'assigned'
                        ? 'queue.wait.assigned_title'
                        : 'queue.wait.title',
                )}
            />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-4">
                <DangerLine emergencyUrl={page.emergencyUrl} />
                <AccountCard>
                    <h2 className="flex min-w-0 items-start gap-2 text-h2 text-text-primary">
                        <Icon icon={icons[state]} className="mt-1" />
                        {/* Only the change is read out, not each new minute. */}
                        <span role="status" className="min-w-0 break-words">
                            {t(`queue.wait.${state}_title`)}
                        </span>
                    </h2>
                    {state === 'waiting' ? <Waiting page={page} /> : null}
                    {state === 'assigned' ? (
                        <>
                            {page.doctor === null ? null : (
                                <Doctor doctor={page.doctor} />
                            )}
                            {page.callUrl === null ? (
                                <p className="text-body text-text-primary">
                                    {page.callClosed ??
                                        t('queue.wait.assigned_body')}
                                </p>
                            ) : (
                                <Button asChild block className={wrapButton}>
                                    {/* A page of its own: only its own answer allows the camera. */}
                                    <a href={page.callUrl}>
                                        {t('queue.wait.call')}
                                    </a>
                                </Button>
                            )}
                        </>
                    ) : null}
                    {isOver ? (
                        <p className="text-body text-text-primary">
                            {t('queue.wait.ended_body')}
                        </p>
                    ) : null}
                    {isLost && !isOver ? (
                        <Alert
                            tone="warning"
                            announce
                            title={t('queue.wait.lost')}
                        />
                    ) : null}
                    <Button
                        asChild
                        variant={isOver ? 'primary' : 'secondary'}
                        className={`${wrapButton} self-start`}
                    >
                        <Link href={page.bookingUrl}>
                            {t(
                                isOver
                                    ? 'queue.wait.to_booking'
                                    : 'queue.wait.to_form',
                            )}
                        </Link>
                    </Button>
                </AccountCard>
                {refused === undefined ? null : (
                    <Alert tone="danger" announce title={refused} />
                )}
                {visit.failure === null ? null : (
                    <Alert
                        tone="danger"
                        announce
                        title={t(`queue.leave.failed_${visit.failure}`)}
                    />
                )}
                {page.leave === null ? null : (
                    <Leave
                        offer={page.leave}
                        feeTaka={page.feeTaka}
                        visit={visit}
                    />
                )}
                <Helplines lines={page.help.helplines} />
                {isOver ? null : (
                    <WithoutIt>
                        <Suspense fallback={null}>
                            <LiveBooking
                                bookingId={page.bookingId}
                                onNews={news}
                            />
                        </Suspense>
                    </WithoutIt>
                )}
            </div>
        </AuthWorkArea>
    );
}
