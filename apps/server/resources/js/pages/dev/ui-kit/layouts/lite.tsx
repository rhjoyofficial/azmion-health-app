// Layout demo: LiteLayout (AD-64 health worker, phone width first) in the chosen state.
import { Head, router } from '@inertiajs/react';
import { useI18n } from '@/kit/i18n/i18n';
import { LiteLayout } from '@/kit/layouts/lite-layout';
import { PageStateBlock } from '@/kit/layouts/page-state';
import { StatusChip } from '@/kit/navigation/top-bars';
import { DemoCards, DemoStateLinks, demoState } from '../demo-content';
import type { DemoProps } from '../demo-content';
import { liteMenu } from '../demo-menus';

export default function LiteLayoutDemo({ state, switches }: DemoProps) {
    const { t } = useI18n();
    const current = demoState(state);

    return (
        <>
            <Head title={t('nav.lite.assist')} />
            <LiteLayout
                title={t('nav.lite.assist')}
                subtitle={t('nav.demo.health_worker')}
                nav={liteMenu}
                activeKey="assist"
                status={
                    <StatusChip tone="warning">
                        {t('nav.status.sandbox')}
                    </StatusChip>
                }
            >
                <DemoStateLinks
                    layout="lite"
                    state={current}
                    switches={switches}
                />
                <PageStateBlock
                    state={current}
                    partialReason="call_service_down"
                    onRetry={() => router.reload()}
                >
                    <DemoCards count={2} />
                </PageStateBlock>
            </LiteLayout>
        </>
    );
}
