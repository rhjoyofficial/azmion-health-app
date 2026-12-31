// A report (AD-53, plan-WP-24 decisions 6 to 9): the days, the sums and the first rows. The file holds the rest and is made of the
// same question. What may not be seen never arrives, so a cell that is missing says "not shown".
import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { StatTile } from '@/kit/display/stat-tile';
import { Alert } from '@/kit/feedback/alert';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { formatDateTime, formatNumber } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import { cn } from '@/lib/utils';
import type { AdminReportPage } from '@/types/report-pages';
import { useCells } from './cells';

type Question = Pick<AdminReportPage, 'from' | 'to'> & {
    only: Record<string, string>;
};

const chosen = (page: AdminReportPage): Question => ({
    from: page.from,
    to: page.to,
    only: Object.fromEntries(
        page.choices.flatMap(({ part, value }) =>
            value === null ? [] : [[part, value]],
        ),
    ),
});

export default function AdminReport(page: AdminReportPage) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const [ordering, setOrdering] = useState<string | null>(null);
    const { orderUrl, report } = page;

    const order = (format: 'csv' | 'xlsx') => {
        if (orderUrl === null) {
            return;
        }

        setOrdering(format);
        run(
            {
                url: orderUrl,
                method: 'post',
                data: { report, format, ...chosen(page) },
            },
            { onFinish: () => setOrdering(null) },
        );
    };

    return (
        <AdminPage
            title={t(`reports.${report}.name`)}
            description={t(`reports.${report}.about`)}
            activeKey="reports-run"
            dialog={dialog}
            actions={
                orderUrl === null ? undefined : (
                    <>
                        {(['csv', 'xlsx'] as const).map((format) => (
                            <Button
                                key={format}
                                variant="secondary"
                                loading={ordering === format}
                                disabled={ordering !== null}
                                onClick={() => order(format)}
                            >
                                {t(`reports.files.order_${format}`)}
                            </Button>
                        ))}
                    </>
                )
            }
        >
            <Which page={page} />
            {/* Another report or another answer begins with its own days. */}
            <Days key={JSON.stringify([report, chosen(page)])} page={page} />
            {page.onlyMonths ? (
                <Alert tone="info" title={t('reports.months_only')} />
            ) : null}
            <Table page={page} />
            <Now now={page.now} />
        </AdminPage>
    );
}

function Which({ page }: { page: AdminReportPage }) {
    const { t } = useI18n();

    return (
        <nav aria-label={t('reports.which')}>
            <ul className="flex flex-wrap gap-2">
                {page.reports.map(({ key, url }) => (
                    <li key={key}>
                        <Link
                            href={url}
                            aria-current={
                                key === page.report ? 'page' : undefined
                            }
                            className={cn(
                                'inline-flex min-h-touch items-center rounded-md border px-4 text-label',
                                key === page.report
                                    ? 'border-border-strong bg-surface-sunken text-text-primary'
                                    : 'border-border-default text-text-link hover:bg-surface-sunken',
                            )}
                        >
                            {t(`reports.${key}.name`)}
                        </Link>
                    </li>
                ))}
            </ul>
        </nav>
    );
}

const pad = (value: number) => String(value).padStart(2, '0');

const lastDayOf = (month: string) => {
    const [year = 0, of = 0] = month.split('-').map(Number);

    return `${month}-${pad(new Date(Date.UTC(year, of, 0)).getUTCDate())}`;
};

/** The two years of months before the running one, the newest first. */
function monthsOver(asOf: string): string[] {
    // Dhaka is 6 hours ahead and has no summer time.
    const now = new Date(new Date(asOf).getTime() + 6 * 3_600_000);

    return Array.from({ length: 24 }, (_, back) => {
        const month = new Date(
            Date.UTC(now.getUTCFullYear(), now.getUTCMonth() - 1 - back, 1),
        );

        return `${month.getUTCFullYear()}-${pad(month.getUTCMonth() + 1)}`;
    });
}

function Days({ page }: { page: AdminReportPage }) {
    const { t } = useI18n();
    const { date } = useCells();
    const errors = usePage().props.errors as Record<string, string>;
    const [question, setQuestion] = useState(() => chosen(page));
    const [loading, setLoading] = useState(false);
    const set = (some: Partial<Question>) =>
        setQuestion((current) => ({ ...current, ...some }));
    const months = monthsOver(page.asOf).map((month) => ({
        value: month,
        label: date(month),
    }));

    return (
        <form
            noValidate
            className="flex flex-wrap items-end gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4"
            onSubmit={(event) => {
                event.preventDefault();
                router.get(`/admin/reports/${page.report}`, question, {
                    preserveScroll: true,
                    onStart: () => setLoading(true),
                    onFinish: () => setLoading(false),
                });
            }}
        >
            <FormField
                label={t(
                    page.onlyMonths ? 'reports.month_from' : 'reports.from',
                )}
                error={errors.from}
                className="w-52 max-sm:w-full"
            >
                {(control) =>
                    page.onlyMonths ? (
                        <Select
                            {...control}
                            placeholder={false}
                            options={months}
                            value={question.from.slice(0, 7)}
                            onChange={(event) =>
                                set({ from: `${event.target.value}-01` })
                            }
                        />
                    ) : (
                        <DateInput
                            {...control}
                            defaultValue={question.from}
                            onValueChange={({ value }) =>
                                set({ from: value ?? '' })
                            }
                        />
                    )
                }
            </FormField>
            <FormField
                label={t(page.onlyMonths ? 'reports.month_to' : 'reports.to')}
                className="w-52 max-sm:w-full"
            >
                {(control) =>
                    page.onlyMonths ? (
                        <Select
                            {...control}
                            placeholder={false}
                            options={months}
                            value={question.to.slice(0, 7)}
                            onChange={(event) =>
                                set({ to: lastDayOf(event.target.value) })
                            }
                        />
                    ) : (
                        <DateInput
                            {...control}
                            defaultValue={question.to}
                            onValueChange={({ value }) =>
                                set({ to: value ?? '' })
                            }
                        />
                    )
                }
            </FormField>
            {page.choices.map(({ part, options }) => (
                <FormField
                    key={part}
                    label={t(`reports.column.${part}`)}
                    className="w-52 max-sm:w-full"
                >
                    {(control) => (
                        <Select
                            {...control}
                            placeholder={false}
                            options={[
                                { value: '', label: t('reports.all') },
                                ...options,
                            ]}
                            value={question.only[part] ?? ''}
                            onChange={({ target }) => {
                                const { [part]: _, ...rest } = question.only;

                                set({
                                    only:
                                        target.value === ''
                                            ? rest
                                            : { ...rest, [part]: target.value },
                                });
                            }}
                        />
                    )}
                </FormField>
            ))}
            <Button type="submit" loading={loading}>
                {t('reports.show')}
            </Button>
        </form>
    );
}

const HEAD = 'px-3 py-2 text-label text-text-secondary';
const CELL = 'px-3 py-2 text-body text-text-primary';

function Table({ page }: { page: AdminReportPage }) {
    const { t, digits, grouping } = useI18n();
    const { cell, date } = useCells();
    const options = { digits, grouping };
    const title = t('reports.files.days_value', {
        from: date(page.from),
        to: date(page.to),
    });
    const side = (unit: string | null) =>
        unit === 'count' || unit === 'taka' || unit === 'seconds'
            ? 'text-right tabular-nums'
            : 'text-left';

    return (
        <AdminCard
            title={title}
            description={t('reports.as_of', {
                time: formatDateTime(page.asOf, options),
            })}
        >
            {page.rows.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('reports.empty')}
                </p>
            ) : (
                <div
                    role="region"
                    aria-label={title}
                    // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- the table scrolls in itself; the keyboard must reach it (WCAG 2.1.1)
                    tabIndex={0}
                    className="max-w-full overflow-x-auto"
                >
                    <table className="w-full border-collapse">
                        <caption className="sr-only">
                            {t(`reports.${page.report}.name`)}, {title}
                        </caption>
                        <thead>
                            <tr>
                                {page.columns.map(({ key, unit }) => (
                                    <th
                                        key={key}
                                        scope="col"
                                        className={cn(HEAD, side(unit))}
                                    >
                                        {t(`reports.column.${key}`)}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {page.rows.map((row, place) => (
                                <tr
                                    // The rows of an answer never move, and not every report has a number in its rows.
                                    // oxlint-disable-next-line react/no-array-index-key
                                    key={place}
                                    className="border-t border-border-default"
                                >
                                    {page.columns.map(({ key, unit }) => (
                                        <td
                                            key={key}
                                            className={cn(
                                                CELL,
                                                side(unit),
                                                row[key] === undefined &&
                                                    'text-text-secondary',
                                            )}
                                        >
                                            {cell(row[key], unit)}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                        <tfoot>
                            <tr className="border-t-2 border-border-strong">
                                {page.columns.map(({ key, unit, adds }, at) =>
                                    at === 0 ? (
                                        <th
                                            key={key}
                                            scope="row"
                                            className={cn(
                                                CELL,
                                                'text-left text-body-strong',
                                            )}
                                        >
                                            {t('reports.sum')}
                                        </th>
                                    ) : (
                                        <td
                                            key={key}
                                            className={cn(
                                                CELL,
                                                side(unit),
                                                'text-body-strong',
                                            )}
                                        >
                                            {adds
                                                ? cell(page.sums[key], unit)
                                                : ''}
                                        </td>
                                    ),
                                )}
                            </tr>
                        </tfoot>
                    </table>
                </div>
            )}
            {page.hasMore ? (
                <p className="text-body text-text-secondary">
                    {t('reports.first_rows', {
                        count: formatNumber(page.rows.length, options),
                    })}
                </p>
            ) : null}
        </AdminCard>
    );
}

function Now({ now }: { now: AdminReportPage['now'] }) {
    const { t } = useI18n();
    const { cell } = useCells();

    return now.length === 0 ? null : (
        <AdminCard
            title={t('reports.now.title')}
            description={t('reports.now.about')}
        >
            <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                {now.map(({ key, unit, value }) => (
                    <li key={key}>
                        <StatTile
                            className="h-full"
                            label={t(`reports.now.${key}`)}
                            value={cell(value, unit)}
                        />
                    </li>
                ))}
            </ul>
        </AdminCard>
    );
}
