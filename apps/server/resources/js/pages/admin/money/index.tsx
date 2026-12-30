// The first page of finance (plan-WP-13 "Routes", decision 44): what we owe to patients, and what
// stands still until somebody does something. Refunds that wait for a second person never run out, so
// they stand here until they are answered.
import { Link } from '@inertiajs/react';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Alert } from '@/kit/feedback/alert';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { MoneyHomePage } from '@/types/payment-pages';
import { Night } from './night';
import { DecideNews, MoneyTabs, Waiting, useDecide } from './parts';

export default function MoneyHome({
    owedTaka,
    heldCount,
    waitingCount,
    stuckCount,
    requestCount,
    differenceCount,
    differencesSince,
    redDifferenceCount = 0,
    night,
    waiting,
    urls,
}: MoneyHomePage) {
    const { t } = useI18n();
    const format = useFormat();
    const decide = useDecide();
    const counts = [
        { key: 'held', count: heldCount, url: urls.held },
        { key: 'stuck', count: stuckCount, url: urls.refunds },
        { key: 'requests', count: requestCount, url: urls.refunds },
        { key: 'waiting', count: waitingCount, url: null },
        {
            key: 'differences',
            count: differenceCount,
            url: urls.differences,
        },
    ];

    return (
        <AdminPage
            title={t('money_office.home.title')}
            description={t('money_office.home.description')}
            activeKey="money"
            dialog={decide.dialog}
        >
            <DecideNews decide={decide} />
            <MoneyTabs current="home" />
            <section className="flex flex-col gap-1 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
                <h2 className="text-h3 text-text-primary">
                    {t('money_office.home.owed')}
                </h2>
                <p className="text-h1 text-text-primary tabular-nums">
                    {format.money(owedTaka)}
                </p>
                <p className="text-body text-text-secondary">
                    {t('money_office.home.owed_hint')}
                </p>
            </section>
            <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                {counts.map(({ key, count, url }) => (
                    <li
                        key={key}
                        className="flex flex-col gap-1 rounded-lg border border-border-default bg-surface-card p-4"
                    >
                        <p className="text-body text-text-primary">
                            {t(`money_office.home.${key}`)}
                        </p>
                        <p className="text-h1 text-text-primary tabular-nums">
                            {format.number(count)}
                        </p>
                        {key === 'differences' && count > 0 ? (
                            <Differences
                                since={differencesSince}
                                redCount={redDifferenceCount}
                            />
                        ) : null}
                        {url === null || count === 0 ? null : (
                            <Link
                                href={url}
                                aria-label={`${t('money_office.home.look')}: ${t(`money_office.home.${key}`)}`}
                                className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                            >
                                {t('money_office.home.look')}
                            </Link>
                        )}
                    </li>
                ))}
            </ul>
            {night === undefined ? null : <Night night={night} />}
            <Waiting list={waiting} decide={decide} />
        </AdminPage>
    );
}

function Differences({
    since,
    redCount,
}: {
    since: string | null;
    redCount: number;
}) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <>
            {since === null ? null : (
                <p className="text-body text-text-secondary">
                    {t('money_office.home.oldest', {
                        date: format.date(since),
                    })}
                </p>
            )}
            {redCount === 0 ? null : (
                <Alert
                    tone="danger"
                    title={t('money_office.home.red_differences', {
                        count: format.number(redCount),
                    })}
                />
            )}
        </>
    );
}
