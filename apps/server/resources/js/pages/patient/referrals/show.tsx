// One referral (plan-WP-12 decision 43, PA-38, FL-42 step 2). HEALTH DATA: the reason goes into no title, address or notice. The patient
// reads who asks, whom to see and why, then says yes to the text or no. After the yes the page leads to the times; the price and the
// booking are those of any consult.
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { GiveConsent } from '@/kit/booking/consent-section';
import { LostLine } from '@/kit/booking/lost-line';
import { useSend } from '@/kit/booking/use-send';
import { Alert } from '@/kit/feedback/alert';
import { OtherErrors } from '@/kit/forms/other-errors';
import { useI18n } from '@/kit/i18n/i18n';
import type { ReferralPage } from '@/types/booking-pages';
import { ReferralBadge, ReferralFactsList } from './parts';

export default function Referral({
    barName,
    referral,
    reason,
    text,
    acceptUrl,
    declineUrl,
    bookUrl,
    toGone,
    bookingUrl,
    listUrl,
}: ReferralPage) {
    const { t } = useI18n();
    const title = t('referrals.one');

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="bookings"
            actingFor={
                barName === null ? null : <ActingForPersonBar name={barName} />
            }
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <Link
                    href={listUrl}
                    className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                >
                    <ArrowLeft aria-hidden className="size-4" />
                    {t('referrals.back')}
                </Link>
                <AccountCard title={t(`referrals.kind.${referral.kind}`)}>
                    <ReferralBadge state={referral.state} />
                    <ReferralFactsList referral={referral} />
                    <div className="flex flex-col gap-1">
                        <h3 className="text-label text-text-secondary">
                            {t('referrals.reason')}
                        </h3>
                        <p className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                            {reason}
                        </p>
                    </div>
                    {bookingUrl === null ? null : (
                        <Button asChild className={`${wrapButton} self-start`}>
                            <Link href={bookingUrl}>
                                {t('referrals.booking')}
                            </Link>
                        </Button>
                    )}
                </AccountCard>
                {toGone ? (
                    <Alert tone="warning" title={t('referrals.to_gone')} />
                ) : null}
                {bookUrl === null ? null : (
                    <AccountCard>
                        <p
                            role="status"
                            className="text-body-strong text-text-primary"
                        >
                            {t('referrals.agreed')}
                        </p>
                        <Button asChild className={`${wrapButton} self-start`}>
                            <Link href={bookUrl}>{t('referrals.book')}</Link>
                        </Button>
                    </AccountCard>
                )}
                {declineUrl === null ? null : (
                    <AccountCard title={t('referrals.answer')}>
                        {text !== null && acceptUrl !== null ? (
                            <GiveConsent
                                text={text}
                                giveUrl={acceptUrl}
                                words={{
                                    tick: t('referrals.tick'),
                                    tickFirst: t('referrals.tick_first'),
                                    give: t('referrals.yes'),
                                }}
                            />
                        ) : referral.state === 'waiting' ? (
                            <Alert
                                tone="warning"
                                title={t('referrals.no_text')}
                            />
                        ) : null}
                        <SayNo
                            url={declineUrl}
                            isAfterYes={referral.state === 'agreed'}
                        />
                    </AccountCard>
                )}
            </div>
        </AuthWorkArea>
    );
}

function SayNo({ url, isAfterYes }: { url: string; isAfterYes: boolean }) {
    const { t } = useI18n();
    const { busy, lost, errors, send } = useSend();

    return (
        <div className="flex min-w-0 flex-col gap-2">
            <OtherErrors errors={errors} fields={[]} />
            <LostLine lost={lost} what="try_again" />
            <LimitLine sending={busy} />
            <p className="text-body text-text-secondary">
                {t('referrals.no_hint')}
            </p>
            <Button
                variant="secondary"
                className={`${wrapButton} self-start`}
                loading={busy}
                onClick={() => send('post', url, {})}
            >
                {t(isAfterYes ? 'referrals.no_after_yes' : 'referrals.no')}
            </Button>
        </div>
    );
}
