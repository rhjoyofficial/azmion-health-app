// PA-54, the health timeline (plan-WP-18 decisions 23 and 24): every event under its month, the
// newest first. An event without a page of its own is words, not a link. The server leaves out what
// the reader may not see, and nothing here says so.
import { Link } from '@inertiajs/react';
import { History } from 'lucide-react';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Timeline, TimelineItem } from '@/kit/display/timeline';
import { StateBlock } from '@/kit/feedback/state-block';
import { applyDigits, formatDate } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { VaultFrame } from '@/kit/vault/vault-frame';
import type { TimelineRow, VaultTimelinePageProps } from '@/types/vault-pages';

const ALLOWED = { filters: [], sorts: [] };

/** The rows of one month together; the server sends them in order, so a month is one run of rows. */
function byMonth(
    rows: TimelineRow[],
): { month: string; rows: TimelineRow[] }[] {
    const months: { month: string; rows: TimelineRow[] }[] = [];

    for (const row of rows) {
        const month = row.occurredOn.slice(0, 7);
        const last = months.at(-1);

        if (last?.month === month) {
            last.rows.push(row);
        } else {
            months.push({ month, rows: [row] });
        }
    }

    return months;
}

export default function VaultTimeline(props: VaultTimelinePageProps) {
    const { t, digits } = useI18n();
    const events = useCursorList<TimelineRow>(
        'entries',
        props.entries,
        ALLOWED,
    );
    const monthName = (month: string) => {
        const [year, number] = month.split('-');

        return t('vault_pages.timeline.month', {
            month: t(`forms.calendar.month.${Number(number)}`),
            year: applyDigits(year, digits),
        });
    };

    return (
        <VaultFrame
            title={t('vault_pages.timeline.title_of', {
                name: props.personName,
            })}
            documentTitle={t('vault_pages.timeline.title')}
            barName={props.barName}
            intro={t('vault_pages.timeline.intro')}
            backUrl={props.backUrl}
        >
            {events.rows.length === 0 ? (
                <StateBlock
                    kind="empty"
                    icon={History}
                    title={t('vault_pages.timeline.empty')}
                    message={t('vault_pages.timeline.empty_hint')}
                />
            ) : (
                byMonth(events.rows).map(({ month, rows }) => (
                    <section key={month} className="flex flex-col gap-3">
                        <h2 className="text-h2 text-text-primary">
                            {monthName(month)}
                        </h2>
                        <Timeline
                            label={monthName(month)}
                            className="rounded-lg border border-border-default bg-surface-card p-4"
                        >
                            {rows.map((row, index) => (
                                <TimelineItem
                                    key={`${row.url ?? row.kind}-${row.occurredOn}-${index}`}
                                    state="event"
                                    last={index === rows.length - 1}
                                    title={
                                        row.url ? (
                                            <Link
                                                href={row.url}
                                                className="inline-flex min-h-touch max-w-full items-center [overflow-wrap:anywhere] text-text-link underline-offset-4 hover:underline"
                                            >
                                                {row.title}
                                            </Link>
                                        ) : (
                                            <span className="[overflow-wrap:anywhere]">
                                                {row.title}
                                            </span>
                                        )
                                    }
                                    meta={`${t(`vault_pages.timeline.kind.${row.kind}`)} · ${formatDate(row.occurredOn, { digits })}`}
                                />
                            ))}
                        </Timeline>
                    </section>
                ))
            )}
            {events.hasMore ? (
                <LoadMore
                    onClick={events.loadMore}
                    loading={events.loadingMore}
                    failed={events.moreFailed}
                />
            ) : null}
        </VaultFrame>
    );
}
