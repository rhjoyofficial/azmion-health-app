// The holding page of `/` (plan-WP-09 decision 47): the starter welcome page is gone and the
// website home is WP-10's. WP-10 replaces the route with its redirect to `/{locale}` and removes
// exactly this page and its test.
import { Head } from '@inertiajs/react';
import { Hourglass } from 'lucide-react';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { WebsiteLayout } from '@/kit/layouts/website-layout';

export default function Holding() {
    const { t } = useI18n();

    return (
        <WebsiteLayout>
            <Head title={t('website_holding.heading')} />
            <div className="mx-auto flex w-full max-w-lg flex-col gap-6 px-4 py-10">
                <h1 className="sr-only">{t('website_holding.heading')}</h1>
                <StateBlock
                    kind="empty"
                    icon={Hourglass}
                    title={t('website_holding.title')}
                    message={t('website_holding.message')}
                />
            </div>
        </WebsiteLayout>
    );
}
