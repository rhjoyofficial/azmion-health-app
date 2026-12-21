// One version of a rule kind (plan-WP-09 decision 12): the RuleSetEditor in the admin frame, with
// the kind and version in the title and Back to the kind's list.
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import { RuleSetEditor } from '@/kit/rules/rule-set-editor';
import { kindLine, kindTitle } from '@/kit/rules/rule-words';
import type { RuleSetPageProps } from '@/types/admin-pages';

export default function RuleSetShow(props: RuleSetPageProps) {
    const { t } = useI18n();

    return (
        <AdminPage
            title={t('admin_rules.page.version_title', {
                kind: kindTitle(t, props.kind),
                n: props.set.versionNo,
            })}
            description={kindLine(t, props.kind)}
            back={{ href: props.actions.back, label: t('admin_common.back') }}
        >
            <RuleSetEditor {...props} />
        </AdminPage>
    );
}
