// PA-78: what can be ordered from a partner.
import { Head, Link } from '@inertiajs/react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import type { ServicesStartPage } from '@/types/service-pages';

export default function ServicesStart(props: ServicesStartPage) {
    const { t } = useI18n();
    const title = t('services.start.title');

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="orders"
            actingFor={
                props.barName === null ? null : (
                    <ActingForPersonBar name={props.barName} />
                )
            }
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                {props.labUrl === null ? (
                    <StateBlock
                        kind="empty"
                        title={t('services.start.closed')}
                        message={t('services.start.closed_hint')}
                    />
                ) : (
                    <AccountCard>
                        <p className="text-body text-text-primary">
                            {t('services.start.lab_hint')}
                        </p>
                        <Button asChild className={`${wrapButton} self-start`}>
                            <Link href={props.labUrl}>
                                {t('services.start.lab')}
                            </Link>
                        </Button>
                    </AccountCard>
                )}
                <Button
                    asChild
                    variant="secondary"
                    className={`${wrapButton} self-start`}
                >
                    <Link href={props.ordersUrl}>
                        {t('services.start.mine')}
                    </Link>
                </Button>
            </div>
        </AuthWorkArea>
    );
}
