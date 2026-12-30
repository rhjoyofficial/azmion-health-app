// Layout demo: AdminLayout (AD-04, AD-03 ribbon) in the chosen state (plan-WP-06 decision 29).
import { Head, router } from '@inertiajs/react';
import { useI18n } from '@/kit/i18n/i18n';
import { PageStateBlock } from '@/kit/layouts/page-state';
import { AdminLayout } from '@/kit/layouts/work-area-layouts';
import { StatusChip } from '@/kit/navigation/top-bars';
import { DemoCards, DemoStateLinks, demoState } from '../demo-content';
import type { DemoProps } from '../demo-content';
import { adminMenu, adminPermissions } from '../demo-menus';

export default function AdminLayoutDemo({ state, switches }: DemoProps) {
    const { t } = useI18n();
    const current = demoState(state);

    return (
        <>
            <Head title={t('admin_nav.applications')} />
            <AdminLayout
                // The gallery never signs anyone out.
                onSignOut={() => undefined}
                title={t('admin_nav.applications')}
                nav={adminMenu}
                activeKey="applications"
                permissions={adminPermissions}
                sampleMode
                user={{
                    name: t('nav.demo.admin'),
                    role: t('nav.demo.role.admin'),
                }}
                status={
                    <StatusChip tone="warning">
                        {t('nav.status.sandbox')}
                    </StatusChip>
                }
                notifications={{ href: '/dev/ui-kit/layouts/admin' }}
            >
                <DemoStateLinks
                    layout="admin"
                    state={current}
                    switches={switches}
                />
                <PageStateBlock
                    state={current}
                    partialReason="switched_off"
                    onRetry={() => router.reload()}
                >
                    <DemoCards count={4} />
                </PageStateBlock>
            </AdminLayout>
        </>
    );
}
