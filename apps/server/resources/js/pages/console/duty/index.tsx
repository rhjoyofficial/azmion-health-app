// The duty desk (plan-WP-12, route table 12b, decisions 38 to 40). No frame of it is drawn, so it is built from the kit. A duty doctor
// keeps it open for a whole shift: it asks the server every ten seconds, rings for an offer, and moves the focus to it. It holds the
// own offer and the own patient, and of everybody else a number.
import { Head, Link, router, usePage } from '@inertiajs/react';
import { CalendarClock, Volume2 } from 'lucide-react';
import { Suspense, lazy, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { wrapButton } from '@/kit/accounts/account-page';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { unlessExpired } from '@/kit/data/stale-write';
import { DutyStatusSwitch } from '@/kit/doctors/duty-status-switch';
import { OfferCard } from '@/kit/duty/offer-card';
import { PatientCard } from '@/kit/duty/patient-card';
import { StaleNote } from '@/kit/duty/stale-note';
import { ALERT_PARTS, useFresh } from '@/kit/duty/use-fresh';
import { useRing } from '@/kit/duty/use-ring';
import { WaitingAlerts } from '@/kit/duty/waiting-alerts';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import { WithoutIt } from '@/kit/notices/without';
import type { DutyDeskPage } from '@/types/queue-pages';

const LiveOffers = lazy(async () => ({
    default: (await import('@/kit/queue/live')).LiveOffers,
}));

const FRESH = [
    'serverNow',
    'shiftEndsAt',
    'switch',
    'waiting',
    'doctors',
    'offer',
    'patient',
    'boardUrl',
    'lineUrl',
    ...ALERT_PARTS,
];

type Answer = 'accept' | 'decline' | 'finish';

export default function DutyDesk(props: DutyDeskPage) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="console"
            title={t('duty_desk.title')}
            activeKey="duty"
        >
            <Head title={t('duty_desk.title')} />
            <div className="mx-auto flex w-full max-w-[900px] flex-col gap-6">
                <Desk {...props} />
            </div>
        </AuthWorkArea>
    );
}

function Desk(props: DutyDeskPage) {
    const { t } = useI18n();
    const { offer, patient, serverNow } = props;
    const [answering, setAnswering] = useState<Answer | null>(null);
    const [refusal, setRefusal] = useState<string>();
    /** The entry this doctor said yes to on this page. */
    const [taken, setTaken] = useState<string>();
    // Also while the page is hidden: the doctor reads something else and still has to hear a patient.
    const fresh = useFresh(FRESH, true);
    const { dutyAlerts } = usePage().props;
    // No sound into a call, and none for a supervisor who has no shift now: for both the word stands there.
    const isQuiet =
        offer !== null || props.shiftEndsAt === null || dutyAlerts?.isInCall;
    const ring = useRing(
        offer !== null && answering === null,
        isQuiet ? null : dutyAlerts,
    );

    const send = (answer: Answer, url: string) => {
        if (answering !== null) {
            return;
        }

        fresh.drop();
        setAnswering(answer);
        setRefusal(undefined);
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    if (answer === 'accept') {
                        setTaken(offer?.entryId);
                    }
                },
                onError: unlessExpired((errors) =>
                    setRefusal(Object.values(errors)[0]),
                ),
                onFinish: () => {
                    setAnswering(null);
                    fresh.ask();
                },
            },
        );
    };

    return (
        <>
            {refusal === undefined ? null : (
                <Alert tone="danger" title={refusal} announce />
            )}
            {fresh.isStale ? <StaleNote onAsk={fresh.ask} /> : null}
            <WaitingAlerts />
            {offer === null ? null : (
                <OfferCard
                    // The same patient may be offered again: a new clock then.
                    key={`${offer.entryId} ${offer.expiresAt}`}
                    offer={offer}
                    serverNow={serverNow}
                    answering={answering === 'finish' ? null : answering}
                    onAnswer={send}
                    onOver={fresh.ask}
                />
            )}
            {patient === null ? null : (
                <PatientCard
                    key={patient.entryId}
                    patient={patient}
                    takesFocus={taken === patient.entryId}
                    finishing={answering === 'finish'}
                    onFinish={(url) => send('finish', url)}
                />
            )}
            {props.shiftEndsAt === null ? (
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
                    <Now {...props} />
                    <AdminCard title={t('roster.duty.title')}>
                        <DutyStatusSwitch
                            duty={{
                                isOnShift: true,
                                shiftEndsAt: props.shiftEndsAt,
                                availability: props.switch,
                                blockedBy:
                                    props.switch === 'busy'
                                        ? 'in_consult'
                                        : null,
                                setUrl:
                                    props.switch === 'busy'
                                        ? null
                                        : props.statusUrl,
                            }}
                        />
                    </AdminCard>
                    {ring.canRing ? (
                        <Sound isReady={ring.isReady} onTurnOn={ring.turnOn} />
                    ) : null}
                </>
            )}
            <WithoutIt>
                <Suspense fallback={null}>
                    <LiveOffers doctorId={props.doctorId} onNews={fresh.news} />
                </Suspense>
            </WithoutIt>
        </>
    );
}

function Now({
    waiting,
    doctors,
    boardUrl,
    lineUrl,
    offer,
    patient,
}: DutyDeskPage) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <AdminCard title={t('duty_desk.now.title')}>
            <div className="flex flex-col gap-4">
                <dl className="flex flex-wrap gap-x-10 gap-y-4">
                    {(
                        [
                            ['waiting', waiting],
                            ['doctors', doctors],
                        ] as const
                    ).map(([word, count]) => (
                        <div key={word} className="flex flex-col gap-1">
                            <dt className="text-label text-text-secondary">
                                {t(`duty_desk.now.${word}`)}
                            </dt>
                            <dd className="text-h1 text-text-primary tabular-nums">
                                {format.number(count)}
                            </dd>
                        </div>
                    ))}
                </dl>
                {offer === null && patient === null ? (
                    <p className="text-body text-text-secondary">
                        {t('duty_desk.now.quiet')}
                    </p>
                ) : null}
                {boardUrl === null ? null : (
                    <div>
                        <Button
                            asChild
                            variant="secondary"
                            className={wrapButton}
                        >
                            <Link href={boardUrl}>
                                {t('duty_desk.board.open')}
                            </Link>
                        </Button>
                    </div>
                )}
                {lineUrl === null ? null : (
                    <div>
                        <Button
                            asChild
                            variant="secondary"
                            className={wrapButton}
                        >
                            <Link href={lineUrl}>
                                {t('duty_desk.now.line')}
                            </Link>
                        </Button>
                    </div>
                )}
            </div>
        </AdminCard>
    );
}

function Sound({
    isReady,
    onTurnOn,
}: {
    isReady: boolean;
    onTurnOn: () => void;
}) {
    const { t } = useI18n();

    if (isReady) {
        return (
            <p role="status" className="text-body text-text-secondary">
                {t('duty_desk.sound.ready')}
            </p>
        );
    }

    return (
        <Alert tone="info" title={t('duty_desk.sound.title')}>
            <p>{t('duty_desk.sound.body')}</p>
            <Button
                variant="secondary"
                icon={Volume2}
                className="mt-3 h-auto min-h-touch py-2 whitespace-normal max-sm:w-full"
                onClick={onTurnOn}
            >
                {t('duty_desk.sound.on')}
            </Button>
        </Alert>
    );
}
