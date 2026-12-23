// The browser's own print, for the legal texts (plan-WP-10 decision 23).
import { Printer } from 'lucide-react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';

export function PrintButton() {
    const { t } = useI18n();

    return (
        <Button
            data-print="hide"
            variant="secondary"
            icon={Printer}
            onClick={() => window.print()}
        >
            {t('site.common.print')}
        </Button>
    );
}
