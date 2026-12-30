// For the admins alone (plan-WP-15 decision 36, T19): if few stars wait longer than many, or one of us refuses only those, it stands here.
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { ReviewsPage } from '@/types/review-pages';

const DECIDED = ['published', 'stars_only', 'refused', 'taken_down'] as const;
const HEAD = 'px-3 py-2 text-left text-label text-text-secondary';
const CELL = 'px-3 py-2 text-body text-text-primary';

export function ReviewCounts({
    numbers: { days, byStars, byStaff },
}: {
    numbers: NonNullable<ReviewsPage['numbers']>;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const states = DECIDED.map((state) => (
        <th key={state} scope="col" className={HEAD}>
            {t(`reviews_desk.state.${state}`)}
        </th>
    ));

    return (
        <AdminCard title={t('reviews_desk.numbers.title', { days })}>
            <p className="text-body text-text-secondary">
                {t('reviews_desk.numbers.hint')}
            </p>
            <Scrolled label={t('reviews_desk.numbers.by_stars')}>
                <thead>
                    <tr>
                        <th scope="col" className={HEAD}>
                            {t('reviews_desk.filter.stars')}
                        </th>
                        <th scope="col" className={HEAD}>
                            {t('reviews_desk.state.waiting')}
                        </th>
                        <th scope="col" className={HEAD}>
                            {t('reviews_desk.numbers.oldest')}
                        </th>
                        {states}
                    </tr>
                </thead>
                <tbody>
                    {byStars.map((row) => (
                        <tr
                            key={row.stars}
                            className="border-t border-border-default"
                        >
                            <th scope="row" className={HEAD}>
                                {t('reviews_desk.stars', { n: row.stars })}
                            </th>
                            <td className={CELL}>
                                {format.number(row.waiting)}
                            </td>
                            <td className={CELL}>
                                {row.oldest === null
                                    ? ''
                                    : t('reviews_desk.numbers.days', {
                                          n: row.oldest,
                                      })}
                            </td>
                            {DECIDED.map((state) => (
                                <td key={state} className={CELL}>
                                    {format.number(row[state])}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </Scrolled>
            {byStaff.length === 0 ? null : (
                <Scrolled label={t('reviews_desk.numbers.by_staff')}>
                    <thead>
                        <tr>
                            <th scope="col" className={HEAD}>
                                {t('reviews_desk.numbers.name')}
                            </th>
                            {states}
                        </tr>
                    </thead>
                    <tbody>
                        {byStaff.map((row, place) => (
                            <tr
                                key={`${row.name} ${place}`}
                                className="border-t border-border-default"
                            >
                                <th scope="row" className={HEAD}>
                                    {row.name ?? t('reviews_desk.numbers.gone')}
                                </th>
                                {DECIDED.map((state) => (
                                    <td key={state} className={CELL}>
                                        {format.number(row[state])}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </Scrolled>
            )}
        </AdminCard>
    );
}

/** A small table that scrolls in itself on a phone, reachable with the keyboard. */
function Scrolled({
    label,
    children,
}: {
    label: string;
    children: React.ReactNode;
}) {
    return (
        <div
            role="region"
            aria-label={label}
            // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- the table scrolls in itself; the keyboard must reach it (WCAG 2.1.1)
            tabIndex={0}
            className="max-w-full overflow-x-auto"
        >
            <table className="w-full border-collapse">
                <caption className="px-3 py-2 text-left text-body-strong text-text-primary">
                    {label}
                </caption>
                {children}
            </table>
        </div>
    );
}
