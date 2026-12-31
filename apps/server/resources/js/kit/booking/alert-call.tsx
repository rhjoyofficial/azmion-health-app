// A call after a dangerous value that did not take place (plan-WP-24 decision D24): the doctor tried, nobody is to blame, and the two ways
// that are there already when somebody still feels unwell. No advice of our own.
import { Link } from '@inertiajs/react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { DangerLine } from '@/kit/booking/help-now';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';

export function AlertCallMissed({
    emergencyUrl,
    doctorUrl,
}: {
    emergencyUrl: string;
    doctorUrl: string | null;
}) {
    const { t } = useI18n();

    return (
        <>
            <Alert tone="info" title={t('booking_mine.alert_call.title')}>
                <div className="flex flex-col items-start gap-3">
                    <p>{t('booking_mine.alert_call.body')}</p>
                    {doctorUrl === null ? null : (
                        <Button asChild className={wrapButton}>
                            <Link href={doctorUrl}>
                                {t('booking_mine.list.book')}
                            </Link>
                        </Button>
                    )}
                </div>
            </Alert>
            <DangerLine emergencyUrl={emergencyUrl} />
        </>
    );
}
