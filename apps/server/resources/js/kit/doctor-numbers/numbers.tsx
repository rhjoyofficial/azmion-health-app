// The numbers of a doctor (plan-WP-19 decision 25, FR-DPT-06), the same for the doctor and for the office. No money and no patient.
import { StatTile } from '@/kit/display/stat-tile';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { WorkNumbers, WorkNumbersSpan } from '@/types/work-pages';

const SPANS = ['today', 'week', 'month'] as const;

export function DoctorNumbers({ numbers }: { numbers: WorkNumbers }) {
    const { t } = useI18n();
    const format = useFormat();
    const { stars } = numbers;

    return (
        <div className="flex min-w-0 flex-col gap-6">
            {SPANS.map((span) => (
                <AdminCard key={span} title={t(`work_numbers.${span}`)}>
                    <Span span={numbers.spans[span]} />
                </AdminCard>
            ))}
            {stars === null ? null : (
                <AdminCard
                    title={t('work_numbers.stars')}
                    description={t('work_numbers.stars_hint')}
                >
                    <p className="text-body text-text-primary">
                        {stars.average === null
                            ? t('work_numbers.stars_few', {
                                  count: stars.fewest,
                              })
                            : t('work_numbers.stars_average', {
                                  // Tenths, in the digits of the reader: the formatter knows whole numbers only.
                                  average: `${format.number(Math.trunc(stars.average))}.${format.number(Math.round(stars.average * 10) % 10)}`,
                              })}
                    </p>
                </AdminCard>
            )}
            {numbers.hiddenUnder === null ? null : (
                <p className="text-label text-text-secondary">
                    {t('work_numbers.hidden_hint', {
                        count: numbers.hiddenUnder,
                    })}
                </p>
            )}
            <p className="text-label text-text-secondary">
                {t('work_numbers.counted', {
                    time: format.dateTime(numbers.countedAt),
                })}
            </p>
        </div>
    );
}

function Span({ span }: { span: WorkNumbersSpan }) {
    const { t } = useI18n();
    const told = (count: number | null) => count ?? t('work_numbers.hidden');
    const minutes = (seconds: number | null) =>
        seconds === null
            ? t(
                  span.consults === null
                      ? 'work_numbers.hidden'
                      : 'work_numbers.none',
              )
            : t('work_numbers.minutes', { count: Math.round(seconds / 60) });

    return (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <StatTile
                trend={null}
                label={t('work_numbers.consults')}
                value={told(span.consults)}
            />
            <StatTile
                trend={null}
                label={t('work_numbers.length')}
                value={minutes(span.lengthSeconds)}
            />
            <StatTile
                trend={null}
                label={t('work_numbers.wait')}
                value={minutes(span.waitSeconds)}
            />
            <StatTile
                trend={null}
                label={t('work_numbers.no_shows')}
                value={told(span.noShows)}
            />
        </div>
    );
}
