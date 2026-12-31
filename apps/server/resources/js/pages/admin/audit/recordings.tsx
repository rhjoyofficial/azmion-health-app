// Who of the office looked at recordings in a month (plan-WP-24 decision 19): numbers for each person and basis, never a recording or a patient.
import { Link } from '@inertiajs/react';
import { applyDigits } from '@/kit/i18n/format';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import type { RecordingViewsPage } from './types';

const linkLook =
    'inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4';

export default function RecordingViews({
    month,
    previousUrl,
    nextUrl,
    rows,
    beforeUrl,
    moreUrl,
}: RecordingViewsPage) {
    const { t, digits } = useI18n();
    const format = useFormat();
    const [year = '', number = ''] = month.split('-');

    return (
        <AdminPage
            title={t('admin_audit.views.title')}
            description={t('admin_audit.views.description')}
            activeKey="recording-views"
        >
            <AdminCard>
                <div className="flex flex-wrap items-center gap-4">
                    <Link href={previousUrl} className={linkLook}>
                        {t('admin_audit.views.previous')}
                    </Link>
                    <p className="text-body-strong text-text-primary">
                        {t('admin_audit.views.month', {
                            month: applyDigits(`${number}/${year}`, digits),
                        })}
                    </p>
                    {nextUrl === null ? null : (
                        <Link href={nextUrl} className={linkLook}>
                            {t('admin_audit.views.next')}
                        </Link>
                    )}
                </div>
                {rows.data.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('admin_audit.views.empty')}
                    </p>
                ) : (
                    <ul className="flex flex-col divide-y divide-border-default">
                        {rows.data.map((row, index) => (
                            <li
                                key={`${row.staff}-${row.basis}-${index}`}
                                className="flex flex-col gap-1 py-3 tabular-nums"
                            >
                                <span className="text-body-strong text-text-primary">
                                    {row.staff} ·{' '}
                                    {t(`admin_audit.views.basis.${row.basis}`)}
                                </span>
                                <span className="text-body text-text-secondary">
                                    {t('admin_audit.views.numbers', {
                                        views: format.number(row.views),
                                        recordings: format.number(
                                            row.recordings,
                                        ),
                                    })}
                                </span>
                                {row.undecided === 0 ? null : (
                                    <span className="text-body text-text-primary">
                                        {t('admin_audit.views.undecided', {
                                            count: format.number(row.undecided),
                                        })}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                <div className="flex flex-wrap gap-4">
                    {beforeUrl === null ? null : (
                        <Link href={beforeUrl} className={linkLook}>
                            {t('admin_audit.views.before')}
                        </Link>
                    )}
                    {moreUrl === null ? null : (
                        <Link href={moreUrl} className={linkLook}>
                            {t('admin_audit.views.more')}
                        </Link>
                    )}
                </div>
            </AdminCard>
        </AdminPage>
    );
}
