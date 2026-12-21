// The history of one setting (plan-WP-09 decision 11; FL-33 step 5): the setting's name and key,
// Back to its editor, and every change, newest first, paginated (SettingHistory).
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import { SettingHistory } from '@/kit/settings/setting-history';
import type { SettingHistoryPageProps } from '@/types/admin-pages';

export default function SettingHistoryPage({
    definition,
    history,
    actions,
}: SettingHistoryPageProps) {
    const { t, locale } = useI18n();

    return (
        <AdminPage
            title={t('admin_settings.history.title', {
                name: definition.label[locale],
            })}
            description={
                <span className="font-mono break-all">{definition.key}</span>
            }
            back={{ href: actions.back, label: t('admin_common.back') }}
        >
            <section className="min-w-0 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
                <SettingHistory
                    data={history}
                    type={definition.type}
                    settingKey={definition.key}
                />
            </section>
        </AdminPage>
    );
}
