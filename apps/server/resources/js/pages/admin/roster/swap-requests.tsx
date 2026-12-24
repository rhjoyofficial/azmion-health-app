// AD-14, the tab "Swap requests".
// Owner: group E2 (plan-WP-11 decision 45). Rendered by admin/roster/index (E1) while that tab is open.
import { SwapDecisions } from '@/kit/doctors/swap-parts';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import type { RosterPageProps } from '@/types/doctors-pages';

export default function RosterSwapRequests({
    swapRequests,
    seatChoices,
}: Pick<RosterPageProps, 'swapRequests' | 'seatChoices'>) {
    const { t } = useI18n();

    return swapRequests.length === 0 ? (
        <StateBlock
            kind="empty"
            title={t('roster_swaps.decide.empty_title')}
            message={t('roster_swaps.decide.empty_message')}
        />
    ) : (
        <section className="flex flex-col gap-3">
            <h2 className="text-h2 text-text-primary">
                {t('roster_swaps.decide.title')}
            </h2>
            <SwapDecisions
                rows={swapRequests}
                choices={seatChoices}
                needsReason
            />
        </section>
    );
}
