// The banner while a dangerous value has no answer of a doctor (plan-WP-18 decision 36 b). It holds no word about health: the list of
// papers may be open while somebody else looks at the screen.
import { Link } from '@inertiajs/react';
import { Button } from '@/kit/actions/button';
import { wrapButton } from '@/kit/accounts/account-page';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';

export function AlertBanner({ alertUrl }: { alertUrl: string | null }) {
    const { t } = useI18n();

    return alertUrl === null ? null : (
        <Alert tone="danger" title={t('vault_pages.alert.banner')}>
            <Button asChild variant="danger" className={`mt-2 ${wrapButton}`}>
                <Link href={alertUrl}>{t('vault_pages.alert.open')}</Link>
            </Button>
        </Alert>
    );
}
