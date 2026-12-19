// AD-38 brand version history (plan-WP-09 decision 56; spec/06 AD-38 "see brand version history").
// A page part of AD-38: every change of the five brand keys, newest first. "Use these values
// again" opens the brand form filled with them; the save goes through the normal preview,
// contrast check, reason and step-up.
import { Link } from '@inertiajs/react';
import { RotateCcw } from 'lucide-react';
import { Button } from '@/kit/actions/button';
import { BrandHistory } from '@/kit/admin/brand-history';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import type { BrandHistoryPageProps } from '@/types/admin-pages';

export default function BrandHistoryPage({
    history,
    actions,
}: BrandHistoryPageProps) {
    const { t } = useI18n();

    return (
        <AdminPage
            title={t('admin_brand.history.title')}
            description={t('admin_brand.history.description')}
            back={{ href: actions.back, label: t('admin_common.back') }}
            actions={
                <Button asChild variant="secondary" icon={RotateCcw}>
                    <Link href={actions.useAgain}>
                        {t('admin_brand.history.use_again')}
                    </Link>
                </Button>
            }
        >
            <AdminCard>
                <BrandHistory history={history} />
            </AdminCard>
        </AdminPage>
    );
}
