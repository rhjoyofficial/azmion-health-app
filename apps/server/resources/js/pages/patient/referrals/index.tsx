// The referrals of one person (plan-WP-12 decision 43, PA-38): who asks, whom to see, and what still waits. The reason stands only on
// the page of one referral: this list may be open while somebody else looks on.
import { Head, Link } from '@inertiajs/react';
import { useAccountList } from '@/kit/accounts/account-list';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import type { ReferralListPage, ReferralRow } from '@/types/booking-pages';
import { ReferralFactsList, ReferralBadge } from './parts';

export default function ReferralList(props: ReferralListPage) {
    const { t } = useI18n();
    const list = useAccountList<ReferralRow>('referrals', props.referrals);
    const title = t('referrals.title');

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
                <Button
                    asChild
                    variant="secondary"
                    className={`${wrapButton} self-start`}
                >
                    <Link href={props.bookingsUrl}>
                        {t('referrals.to_bookings')}
                    </Link>
                </Button>
                {list.failed ? (
                    <StateBlock kind="error" onRetry={list.retry} />
                ) : list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        title={t('referrals.empty.title')}
                        message={t('referrals.empty.message')}
                    />
                ) : (
                    <ul
                        aria-label={title}
                        aria-busy={list.busy || undefined}
                        className="flex flex-col gap-4"
                    >
                        {list.rows.map(({ referral, url }) => (
                            <li key={url}>
                                <AccountCard>
                                    <ReferralBadge state={referral.state} />
                                    <h2 className="text-h3 text-text-primary">
                                        {t(`referrals.kind.${referral.kind}`)}
                                    </h2>
                                    <ReferralFactsList referral={referral} />
                                    <Button
                                        asChild
                                        variant={
                                            referral.state === 'waiting'
                                                ? 'primary'
                                                : 'secondary'
                                        }
                                        className={`${wrapButton} self-start`}
                                    >
                                        <Link href={url}>
                                            {t('referrals.open')}
                                        </Link>
                                    </Button>
                                </AccountCard>
                            </li>
                        ))}
                    </ul>
                )}
                {list.footer}
            </div>
        </AuthWorkArea>
    );
}
