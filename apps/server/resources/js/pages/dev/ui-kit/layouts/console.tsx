// Layout demo: ConsoleLayout (DC-04) in the chosen state (plan-WP-06 decision 29).
import { Head, router } from '@inertiajs/react';
import { useI18n } from '@/kit/i18n/i18n';
import { PageStateBlock } from '@/kit/layouts/page-state';
import { ConsoleLayout } from '@/kit/layouts/work-area-layouts';
import { StatusChip } from '@/kit/navigation/top-bars';
import { DemoCards, DemoStateLinks, demoState } from '../demo-content';
import type { DemoProps } from '../demo-content';
import { consoleMenu } from '../demo-menus';

export default function ConsoleLayoutDemo({ state, switches }: DemoProps) {
    const { t } = useI18n();
    const current = demoState(state);

    return (
        <>
            <Head title={t('nav.console.today')} />
            <ConsoleLayout
                // The gallery never signs anyone out.
                onSignOut={() => undefined}
                title={t('nav.console.today')}
                nav={consoleMenu}
                activeKey="today"
                user={{
                    name: t('nav.demo.doctor'),
                    role: t('nav.demo.role.doctor'),
                }}
                status={
                    <StatusChip tone="success">
                        {t('nav.status.online')}
                    </StatusChip>
                }
                notifications={{
                    href: '/dev/ui-kit/layouts/console',
                    count: 2,
                }}
            >
                <DemoStateLinks
                    layout="console"
                    state={current}
                    switches={switches}
                />
                <PageStateBlock
                    state={current}
                    partialReason="ai_unavailable"
                    onRetry={() => router.reload()}
                >
                    <DemoCards count={4} />
                </PageStateBlock>
            </ConsoleLayout>
        </>
    );
}
