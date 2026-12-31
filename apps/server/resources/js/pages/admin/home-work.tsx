// The numbers of the own work and the desk (AD-04, AD-05; plan-WP-24 decisions 4, 5 and 9). What stands here is
// decided on the server: a small number never arrives, and a line without an address is done elsewhere.
import { Link, router } from '@inertiajs/react';
import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { Disclosure } from '@/kit/display/disclosure';
import { StatTile } from '@/kit/display/stat-tile';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import {
    applyDigits,
    formatDateTime,
    formatMoney,
    formatNumber,
    formatTime,
} from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    StaffDeskLine,
    StaffHomeWork,
    StaffTile,
} from '@/types/auth-pages';

export function HomeWork({ work }: { work: StaffHomeWork }) {
    if (work.tiles.length === 0 && work.desk.length === 0) {
        return null;
    }

    return (
        <>
            {work.tiles.length > 0 ? <Numbers work={work} /> : null}
            {/* Whoever sees only months has no work here, so an empty desk says nothing. */}
            {work.span === 'day' ? <Desk lines={work.desk} /> : null}
            {work.againUrl ? <CountAgain url={work.againUrl} /> : null}
        </>
    );
}

function Card({
    title,
    aside,
    children,
}: {
    title: string;
    aside?: ReactNode;
    children: ReactNode;
}) {
    const headingId = useId();

    return (
        <section
            aria-labelledby={headingId}
            className="flex flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4"
        >
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id={headingId} className="text-h2 text-text-primary">
                    {title}
                </h2>
                {aside}
            </div>
            {children}
        </section>
    );
}

function Numbers({ work }: { work: StaffHomeWork }) {
    const { t, digits, grouping } = useI18n();
    const isMonth = work.span === 'month';
    const title = isMonth
        ? applyDigits((work.month ?? '').split('-').reverse().join('/'), digits)
        : t('staff_home.numbers.day');

    return (
        <Card
            title={title}
            aside={
                isMonth ? null : (
                    <span className="text-caption-regular text-text-secondary">
                        {t('staff_home.numbers.as_of', {
                            time: formatTime(work.asOf, { digits, grouping }),
                        })}
                    </span>
                )
            }
        >
            {isMonth ? (
                <p className="text-body text-text-secondary">
                    {t('staff_home.numbers.months_only')}
                </p>
            ) : null}
            <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                {work.tiles.map((tile) => (
                    <li key={tile.key}>
                        <Tile tile={tile} isMonth={isMonth} />
                    </li>
                ))}
            </ul>
            {work.tiles.some((tile) => tile.state === 'small') ? (
                <p className="text-caption-regular text-text-secondary">
                    {t('staff_home.numbers.small_why')}
                </p>
            ) : null}
            <Disclosure title={t('staff_home.numbers.what')}>
                <dl className="flex flex-col gap-3">
                    {work.tiles.map((tile) => (
                        <div key={tile.key}>
                            <dt className="text-body-strong text-text-primary">
                                {t(`staff_home.number.${tile.key}.name`)}
                            </dt>
                            <dd className="text-body text-text-secondary">
                                {t(`staff_home.number.${tile.key}.what`)}
                            </dd>
                        </div>
                    ))}
                </dl>
            </Disclosure>
        </Card>
    );
}

function Tile({ tile, isMonth }: { tile: StaffTile; isMonth: boolean }) {
    const { t, digits, grouping } = useI18n();
    const name = t(`staff_home.number.${tile.key}.name`);
    const say = (value: number) => {
        const options = { digits, grouping };

        if (tile.unit === 'taka') {
            return formatMoney(value, options);
        }

        return tile.unit === 'seconds'
            ? t('staff_home.numbers.minutes', {
                  minutes: formatNumber(Math.floor(value / 60), options),
                  seconds: formatNumber(value % 60, options),
              })
            : formatNumber(value, options);
    };
    const words = { empty: 'none', small: 'small', unread: 'unread' } as const;

    return (
        <StatTile
            className="h-full"
            trend={null}
            label={
                tile.url ? (
                    <Link
                        href={tile.url}
                        className="text-text-link underline underline-offset-2"
                    >
                        {name}
                    </Link>
                ) : (
                    name
                )
            }
            value={
                <>
                    {tile.state === 'shown' && tile.value !== null ? (
                        say(tile.value)
                    ) : (
                        <span className="text-body text-text-secondary">
                            {t(
                                `staff_home.numbers.${words[tile.state as keyof typeof words]}`,
                            )}
                        </span>
                    )}
                    {tile.before === null ? null : (
                        <span className="block text-caption-regular text-text-secondary">
                            {t(
                                isMonth
                                    ? 'staff_home.numbers.before_month'
                                    : 'staff_home.numbers.before_day',
                                { value: say(tile.before) },
                            )}
                        </span>
                    )}
                </>
            }
        />
    );
}

function Desk({ lines }: { lines: StaffDeskLine[] }) {
    const { t } = useI18n();

    return (
        <Card title={t('staff_home.desk.title')}>
            {lines.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('staff_home.desk.empty')}
                </p>
            ) : (
                <ul className="flex flex-col divide-y divide-border-default">
                    {lines.map((line) => (
                        <DeskRow key={line.key} line={line} />
                    ))}
                </ul>
            )}
        </Card>
    );
}

function DeskRow({ line }: { line: StaffDeskLine }) {
    const { t, digits, grouping } = useI18n();
    const options = { digits, grouping };
    const name = t(`staff_home.desk.${line.key}`);
    const count = formatNumber(line.count ?? 0, options);
    const about = line.isUnread
        ? t('staff_home.desk.unread')
        : line.since
          ? t(
                line.isDue
                    ? 'staff_home.desk.due'
                    : 'staff_home.desk.waits_since',
                { time: formatDateTime(line.since, options) },
            )
          : null;

    return (
        <li className="flex min-h-touch flex-wrap items-center justify-between gap-x-4 gap-y-1 py-3">
            <div className="flex min-w-0 flex-col gap-1">
                {line.url ? (
                    <Link
                        href={line.url}
                        className="text-body-strong text-text-link underline underline-offset-2"
                    >
                        {name}
                    </Link>
                ) : (
                    <span className="text-body-strong text-text-primary">
                        {name}
                    </span>
                )}
                {about ? (
                    <span className="text-caption-regular text-text-secondary">
                        {about}
                    </span>
                ) : null}
                {line.key === 'unsigned' && !line.isUnread ? (
                    <span className="text-caption-regular text-text-secondary">
                        {t('staff_home.desk.unsigned_note')}
                    </span>
                ) : null}
            </div>
            {line.isUnread ? null : (
                <span className="flex items-center gap-2">
                    {line.late > 0 ? (
                        <Badge tone="danger">
                            {t('staff_home.desk.late', {
                                count: formatNumber(line.late, options),
                            })}
                        </Badge>
                    ) : null}
                    <span className="text-h3 text-text-primary tabular-nums">
                        {line.hasMore
                            ? t('staff_home.desk.more', { count })
                            : count}
                    </span>
                </span>
            )}
        </li>
    );
}

function CountAgain({ url }: { url: string }) {
    const { t } = useI18n();
    const [day, setDay] = useState<string | null>(null);
    const [error, setError] = useState<string>();
    const [busy, setBusy] = useState(false);

    return (
        <Disclosure title={t('staff_home.again.title')}>
            <form
                noValidate
                className="flex max-w-sm flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();

                    if (day === null) {
                        setError(t('staff_home.again.wrong_day'));

                        return;
                    }

                    router.post(
                        `${url}/${day}/again`,
                        {},
                        {
                            preserveScroll: true,
                            onStart: () => {
                                setBusy(true);
                                setError(undefined);
                            },
                            onError: (errors) => setError(errors.day),
                            onFinish: () => setBusy(false),
                        },
                    );
                }}
            >
                <FormField
                    label={t('staff_home.again.day')}
                    hint={t('staff_home.again.hint')}
                    error={error}
                    required
                >
                    {(control) => (
                        <DateInput
                            {...control}
                            onValueChange={(result) => setDay(result.value)}
                        />
                    )}
                </FormField>
                <Button type="submit" className="self-start" loading={busy}>
                    {t('staff_home.again.go')}
                </Button>
            </form>
        </Disclosure>
    );
}
