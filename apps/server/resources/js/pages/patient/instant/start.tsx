// "A doctor now": how long it takes, what it costs, and the way into the line (plan-WP-12 decisions 34 to 37 and 40). What cannot be
// bought has no button and says why. 999 stands above everything, and first of all for somebody who ticked a danger sign.
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import {
    AccountCard,
    useIntoView,
    wrapButton,
} from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { BeforeBooking } from '@/kit/booking/before-booking';
import { DangerLine, Helplines, HelpInWindow } from '@/kit/booking/help-now';
import { useBookingVisit } from '@/kit/booking/use-booking-visit';
import { Alert } from '@/kit/feedback/alert';
import { EmergencyBlock } from '@/kit/feedback/emergency';
import { RadioGroup } from '@/kit/forms/radio-group';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { useNextPage } from '@/lib/next-page';
import type { BookingMode } from '@/types/booking-pages';
import type { InstantStartPage } from '@/types/queue-pages';

/** Is a doctor there, and how long does it take? */
function Now({ page }: { page: InstantStartPage }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <AccountCard title={t(`queue.start.${page.state}_title`)}>
            <p className="text-body text-text-primary">
                {page.state === 'closed'
                    ? page.opensAt === null
                        ? t('queue.start.closed_body')
                        : t('queue.start.closed_until', {
                              time: format.dateTime(page.opensAt),
                          })
                    : t(`queue.start.${page.state}_body`, {
                          minutes: page.waitMinutes ?? 0,
                      })}
            </p>
            {page.state === 'open' ? null : (
                <Button
                    asChild
                    variant="secondary"
                    className={`${wrapButton} self-start`}
                >
                    <Link href={page.bookUrl}>{t('queue.start.to_book')}</Link>
                </Button>
            )}
        </AccountCard>
    );
}

function Order({ page, joinUrl }: { page: InstantStartPage; joinUrl: string }) {
    const { t } = useI18n();
    const format = useFormat();
    const visit = useBookingVisit();
    const nextPage = useNextPage();
    const [picked, setPicked] = useState<BookingMode | null>(null);
    const chosen =
        page.modes.find(({ mode }) => mode === picked) ?? page.modes[0];

    if (chosen === undefined) {
        return null;
    }

    const send = () => {
        if (!visit.busy) {
            router.post(
                joinUrl,
                {
                    mode: chosen.mode,
                    fee_shown_taka: chosen.feeTaka,
                    danger_check_id: page.dangerCheckId,
                    urgent: page.isUrgent,
                },
                nextPage(visit.options({ preserveState: true })),
            );
        }
    };

    return (
        <AccountCard title={t('queue.start.how')}>
            <RadioGroup
                label={t('queue.start.mode')}
                options={page.modes.map(({ mode, feeTaka }) => ({
                    value: mode,
                    label: t('queue.start.mode_price', {
                        mode: t(`booking.mode.${mode}`),
                        taka: format.money(feeTaka),
                    }),
                }))}
                value={chosen.mode}
                onChange={setPicked}
                disabled={visit.busy}
            />
            <p className="text-body text-text-secondary">
                {t('queue.start.money_back')}
            </p>
            {visit.failure === null ? null : (
                <Alert
                    tone="danger"
                    announce
                    title={t(`queue.start.failed_${visit.failure}`)}
                />
            )}
            <Button
                block
                className={wrapButton}
                loading={visit.busy}
                onClick={send}
            >
                {chosen.feeTaka === 0
                    ? t('queue.start.join')
                    : t('queue.start.pay', {
                          taka: format.money(chosen.feeTaka),
                      })}
            </Button>
        </AccountCard>
    );
}

/** The next step, and only one: go on with the running one, answer the questions, or join. */
function Next({ page }: { page: InstantStartPage }): ReactNode {
    const { t } = useI18n();

    if (page.runningUrl !== null) {
        return (
            <AccountCard title={t('queue.start.running_title')}>
                <p className="text-body text-text-primary">
                    {t('queue.start.running_body')}
                </p>
                <Button asChild block className={wrapButton}>
                    <Link href={page.runningUrl}>
                        {t('queue.start.running')}
                    </Link>
                </Button>
            </AccountCard>
        );
    }
    if (page.state !== 'open') {
        return null;
    }
    if (page.dangerUrl !== null) {
        return (
            <AccountCard title={t('queue.start.danger_title')}>
                <p className="text-body text-text-primary">
                    {t('queue.start.danger_body')}
                </p>
                <Button asChild block className={wrapButton}>
                    <Link href={page.dangerUrl}>{t('queue.start.danger')}</Link>
                </Button>
            </AccountCard>
        );
    }
    if (page.modes.length === 0) {
        return <Alert tone="info" title={t('queue.start.no_price')} />;
    }

    return page.joinUrl === null ? null : (
        <Order page={page} joinUrl={page.joinUrl} />
    );
}

export default function InstantStart(page: InstantStartPage) {
    const { t } = useI18n();
    const { props } = usePage();
    const refused = Object.values(
        (props.errors ?? {}) as Record<string, string | undefined>,
    ).find(Boolean);
    const news = useIntoView(refused);

    return (
        <AuthWorkArea
            surface="patient_web"
            title={t('queue.start.title')}
            activeKey="book"
            actingFor={
                page.barName === null ? null : (
                    <ActingForPersonBar name={page.barName} />
                )
            }
            sessionWindow={<HelpInWindow lines={page.help.helplines} />}
        >
            <Head title={t('queue.start.title')} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-4">
                {page.isUrgent ? (
                    <>
                        <EmergencyBlock hospitalsHref={page.emergencyUrl} />
                        <Helplines lines={page.help.helplines} />
                        <Alert
                            tone="warning"
                            title={t('queue.start.urgent_title')}
                        >
                            {t('queue.start.urgent_body')}
                        </Alert>
                    </>
                ) : (
                    <DangerLine emergencyUrl={page.emergencyUrl} />
                )}
                <div ref={news} className="flex flex-col empty:hidden">
                    {refused === undefined ? null : (
                        <Alert tone="danger" announce title={refused} />
                    )}
                </div>
                <BeforeBooking page={page} />
                <Now page={page} />
                <Next page={page} />
            </div>
        </AuthWorkArea>
    );
}
