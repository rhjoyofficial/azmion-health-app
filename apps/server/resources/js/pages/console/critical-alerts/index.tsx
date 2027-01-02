// The dangerous values before a doctor on duty (plan-WP-18 decisions 31 and 32): no name and no number, because the page stays open for
// a whole shift. It asks the server every ten seconds; that is the page asking, not the person, so it keeps nobody signed in.
import { Head, Link } from '@inertiajs/react';
import { BellRing, CalendarClock } from 'lucide-react';
import { useId } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useFresh } from '@/kit/duty/use-fresh';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { DutyAlertRow, DutyAlertsPageProps } from '@/types/vault-pages';
import { AlertStateLine } from './parts/alert-state';

const LIST = '/console/critical-alerts';
const FRESH = ['alerts', 'nextUrl', 'isOnDuty', 'menuCounts'];
const TABS = ['open', 'closed'] as const;

export default function CriticalAlerts(props: DutyAlertsPageProps) {
    const { t } = useI18n();
    const { tab, alerts, nextUrl, isOnDuty } = props;
    const fresh = useFresh(FRESH, true);
    const title = t('console_vault.alerts.title');

    return (
        <AuthWorkArea
            surface="console"
            title={title}
            activeKey="critical-alerts"
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-[900px] flex-col gap-6">
                {fresh.isStale ? (
                    <Alert
                        tone="warning"
                        announce
                        title={t('console_vault.alerts.stale')}
                    >
                        <p>{t('console_vault.alerts.stale_hint')}</p>
                        <Button
                            variant="secondary"
                            className="mt-3"
                            onClick={fresh.ask}
                        >
                            {t('common.actions.retry')}
                        </Button>
                    </Alert>
                ) : null}
                {isOnDuty ? (
                    <>
                        <p className="text-body text-text-secondary">
                            {t('console_vault.alerts.intro')}
                        </p>
                        <nav aria-label={t('console_vault.alerts.tabs')}>
                            <ul className="flex gap-1 border-b border-border-default">
                                {TABS.map((one) => (
                                    <li key={one}>
                                        <Link
                                            href={
                                                one === 'closed'
                                                    ? `${LIST}?tab=closed`
                                                    : LIST
                                            }
                                            aria-current={
                                                one === tab ? 'page' : undefined
                                            }
                                            className={cn(
                                                '-mb-px inline-flex min-h-touch items-center border-b-2 px-3 text-label',
                                                one === tab
                                                    ? 'border-surface-primary text-text-link'
                                                    : 'border-transparent text-text-primary hover:text-text-link',
                                            )}
                                        >
                                            {t(
                                                `console_vault.alerts.tab.${one}`,
                                            )}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </nav>
                        {alerts.length === 0 ? (
                            <StateBlock
                                kind="empty"
                                icon={BellRing}
                                title={t(`console_vault.alerts.empty.${tab}`)}
                                message={t('console_vault.alerts.empty_hint')}
                            />
                        ) : (
                            <ul
                                aria-label={title}
                                className="flex flex-col gap-4"
                            >
                                {alerts.map((row) => (
                                    <Row key={row.url} row={row} />
                                ))}
                            </ul>
                        )}
                        {nextUrl === null ? null : (
                            <Button
                                asChild
                                variant="secondary"
                                className="self-start"
                            >
                                <Link href={nextUrl}>
                                    {t('console_vault.alerts.next')}
                                </Link>
                            </Button>
                        )}
                    </>
                ) : (
                    <StateBlock
                        kind="empty"
                        icon={CalendarClock}
                        title={t('console_vault.alerts.off_duty')}
                        message={t('console_vault.alerts.off_duty_hint')}
                    />
                )}
            </div>
        </AuthWorkArea>
    );
}

function Row({ row }: { row: DutyAlertRow }) {
    const { t } = useI18n();
    const format = useFormat();
    const aboutId = useId();

    return (
        <li className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border-default bg-surface-card p-4">
            <div id={aboutId} className="flex min-w-0 flex-col gap-2">
                <p className="text-body-strong wrap-anywhere text-text-primary">
                    {row.name}
                </p>
                <AlertStateLine
                    state={row.state}
                    secondsLeft={row.secondsLeft}
                    isNobodyTold={row.isNobodyTold}
                />
                <p className="text-body text-text-secondary">
                    {t('console_vault.alerts.raised', {
                        time: format.dateTime(row.raisedAt),
                    })}
                </p>
            </div>
            <Button asChild>
                <Link href={row.url} aria-describedby={aboutId}>
                    {t('console_vault.alerts.open')}
                </Link>
            </Button>
        </li>
    );
}
