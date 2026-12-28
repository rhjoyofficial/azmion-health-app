// What a sum is made of, and the sum: the lines as the server wrote them (PriceLine). Nothing is added up here.
import { MoneyText } from '@/kit/display/text';
import { formatMoney } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { PriceLine } from '@/types/payment-pages';

export function PriceLines({
    lines,
    totalLabel,
    totalTaka,
}: {
    lines: PriceLine[];
    totalLabel: string;
    totalTaka: number;
}) {
    const { t, digits, grouping } = useI18n();

    return (
        <dl className="flex min-w-0 flex-col gap-2 text-body text-text-primary">
            {lines.map(({ kind, taka }, place) => (
                <div
                    // A basket may hold two lines of one kind, and they never change their order.
                    key={`${kind}-${place}`}
                    className="flex flex-wrap items-baseline justify-between gap-x-4"
                >
                    <dt className="min-w-0 break-words">
                        {t(`payments.line.${kind}`)}
                    </dt>
                    <dd className="whitespace-nowrap tabular-nums">
                        {taka < 0 ? '-' : null}
                        {formatMoney(Math.abs(taka), { digits, grouping })}
                    </dd>
                </div>
            ))}
            <div className="flex flex-wrap items-baseline justify-between gap-x-4 border-t border-border-default pt-3">
                <dt className="text-body-strong">{totalLabel}</dt>
                <dd>
                    <MoneyText taka={totalTaka} className="text-h2" />
                </dd>
            </div>
        </dl>
    );
}
