// The prescriptions of one person, newest first (plan-WP-17 decision 36). HEALTH DATA: no diagnosis and no name of a medicine stands in the
// list, because a family shares the phone.
import { Head, Link } from '@inertiajs/react';
import { useId } from 'react';
import { useAccountList } from '@/kit/accounts/account-list';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Badge } from '@/kit/display/badge';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    RxPatientListPage,
    RxPatientRow,
} from '@/types/prescriptions-patient';

export default function Prescriptions(props: RxPatientListPage) {
    const { t } = useI18n();
    const list = useAccountList<RxPatientRow>(
        'prescriptions',
        props.prescriptions,
    );
    const title = t('rx_my.title');

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="prescriptions"
            actingFor={
                props.barName === null ? null : (
                    <ActingForPersonBar name={props.barName} />
                )
            }
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                {list.failed ? (
                    <StateBlock kind="error" onRetry={list.retry} />
                ) : list.rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        title={t('rx_my.list.empty')}
                        message={t('rx_my.list.empty_hint')}
                    />
                ) : (
                    <ul
                        aria-label={title}
                        aria-busy={list.busy || undefined}
                        className="flex flex-col gap-4"
                    >
                        {list.rows.map((row) => (
                            <li key={row.id}>
                                <Row row={row} />
                            </li>
                        ))}
                    </ul>
                )}
                {list.footer}
            </div>
        </AuthWorkArea>
    );
}

function Row({ row }: { row: RxPatientRow }) {
    const { t, digits, locale } = useI18n();
    const format = useFormat();
    const aboutId = useId();

    return (
        <AccountCard>
            <div id={aboutId} className="flex min-w-0 flex-col gap-1">
                <div className="flex flex-wrap items-center gap-2">
                    {row.status === 'cancelled' ? (
                        <Badge tone="danger">
                            {t('rx_my.list.cancelled')}
                        </Badge>
                    ) : row.isRunning ? (
                        <Badge tone="success">{t('rx_my.list.running')}</Badge>
                    ) : null}
                </div>
                <h2 className="text-body-strong text-text-primary">
                    {t('rx_my.list.about', { date: format.date(row.date) })}
                </h2>
                <p className="text-body wrap-anywhere text-text-primary">
                    {locale === 'bn'
                        ? (row.doctorNameBn ?? row.doctorNameEn)
                        : row.doctorNameEn}
                </p>
                <p className="text-body text-text-secondary">
                    {t('rx_my.list.medicines', {
                        n: applyDigits(String(row.medicines), digits),
                    })}
                </p>
            </div>
            <Button
                asChild
                variant="secondary"
                className={`${wrapButton} self-start`}
            >
                <Link href={row.url} aria-describedby={aboutId}>
                    {t('rx_my.list.open')}
                </Link>
            </Button>
        </AccountCard>
    );
}
