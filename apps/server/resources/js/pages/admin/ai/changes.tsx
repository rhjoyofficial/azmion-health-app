// What doctors made of the drafts of the AI (AD-31, plan-WP-20 decision 21): numbers for the medical lead, never a word of a draft.
import { Link } from '@inertiajs/react';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import { Alert } from '@/kit/feedback/alert';
import { applyDigits } from '@/kit/i18n/format';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { AdminAiChangesPage } from '@/types/ai-pages';

const linkLook =
    'inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4';

export default function AiChanges({
    month,
    previousUrl,
    nextUrl,
    rows,
    moreUrl,
}: AdminAiChangesPage) {
    const { t, digits } = useI18n();
    const format = useFormat();
    const [year = '', number = ''] = month.split('-');

    return (
        <AdminPage
            title={t('admin_ai.changes.title')}
            description={t('admin_ai.changes.description')}
            activeKey="ai"
        >
            <Alert tone="info" title={t('admin_ai.changes.tired')} />
            <AdminCard>
                <div className="flex flex-wrap items-center gap-4">
                    <Link href={previousUrl} className={linkLook}>
                        {t('admin_ai.usage.previous')}
                    </Link>
                    <p className="text-body-strong text-text-primary">
                        {t('admin_ai.usage.month', {
                            month: applyDigits(`${number}/${year}`, digits),
                        })}
                    </p>
                    {nextUrl === null ? null : (
                        <Link href={nextUrl} className={linkLook}>
                            {t('admin_ai.usage.next')}
                        </Link>
                    )}
                </div>
                {rows.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('admin_ai.changes.empty')}
                    </p>
                ) : (
                    <ul className="flex flex-col divide-y divide-border-default">
                        {rows.map((row, index) => (
                            <li
                                key={`${row.doctorName}-${row.kind}-${index}`}
                                className="flex flex-col gap-1 py-3"
                            >
                                <span className="text-body-strong text-text-primary">
                                    {row.doctorName} ·{' '}
                                    {t(`admin_ai.changes.kind.${row.kind}`)}
                                </span>
                                <span className="text-body text-text-secondary tabular-nums">
                                    {t('admin_ai.changes.numbers', {
                                        drafts: format.number(row.drafts),
                                        kept: format.number(row.kept),
                                        edited: format.number(row.edited),
                                        removed: format.number(row.removed),
                                        added: format.number(row.added),
                                    })}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
                {moreUrl === null ? null : (
                    <Link href={moreUrl} className={linkLook}>
                        {t('admin_ai.changes.more')}
                    </Link>
                )}
            </AdminCard>
        </AdminPage>
    );
}
