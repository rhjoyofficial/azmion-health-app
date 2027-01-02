// The word about dangerous values that nobody has taken yet, at the top of the pages of the console that ask the server again by
// themselves. How many, and the way there: nothing about a person (plan-WP-18 decision 31).
import { Link, usePage } from '@inertiajs/react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';

export function WaitingAlerts() {
    const { t } = useI18n();
    const { dutyAlerts } = usePage().props;

    if (!dutyAlerts) {
        return null;
    }

    return (
        <Alert
            tone="danger"
            announce
            title={t('duty_desk.alerts', { count: dutyAlerts.waiting })}
        >
            <Button asChild variant="secondary" className={wrapButton}>
                <Link href="/console/critical-alerts">
                    {t('duty_desk.alerts.open')}
                </Link>
            </Button>
        </Alert>
    );
}
