// Compare a version with the version in use (plan-WP-09 decision 21), before submit and before
// publish. With no version in use every entry is new.
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import { VersionDiff } from '@/kit/rules/version-diff';
import type { RuleSetDiffPageProps } from '@/types/admin-pages';

export default function RuleSetDiff({
    kind,
    set,
    against,
    added,
    removed,
    changed,
    actions,
}: RuleSetDiffPageProps) {
    const { t } = useI18n();

    return (
        <AdminPage
            title={t('admin_rules.compare')}
            description={
                against
                    ? t('admin_rules.diff.against', {
                          n: set.versionNo,
                          m: against.versionNo,
                      })
                    : t('admin_rules.diff.no_active')
            }
            back={{ href: actions.back, label: t('admin_common.back') }}
        >
            <VersionDiff
                kind={kind}
                added={added}
                removed={removed}
                changed={changed}
            />
        </AdminPage>
    );
}
