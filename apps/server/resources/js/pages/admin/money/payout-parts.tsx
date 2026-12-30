// What the pages about payouts share: the whole number of an account, and the state of a batch.
import { useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
import type { BatchStatus } from '@/types/payout-pages';
import type { Decide } from './parts';

/**
 * The whole account, when somebody asks for it, after the PIN. It lives in this card alone and is gone with it;
 * the server writes down who read it.
 */
export function useWholeAccount<Facts>(
    url: string | null,
    { confirmFirst }: Decide,
) {
    const { t } = useI18n();
    const [facts, setFacts] = useState<Facts | null>(null);
    const [problem, setProblem] = useState<string | null>(null);
    const [isAsking, setAsking] = useState(false);
    const ask = async () => {
        if (url === null) {
            return;
        }

        setAsking(true);
        setProblem(null);
        const answer = await requestJson<Facts>(url);
        setAsking(false);

        if (answer.ok) {
            setFacts(answer.data);
        } else if (answer.code === 'step_up_required' && confirmFirst) {
            confirmFirst(() => void ask());
        } else {
            setProblem(
                answer.message ?? t('money_office.account.number_failed'),
            );
        }
    };

    // Paid by now, or no longer to be paid: the number goes from the screen too.
    return {
        facts: url === null ? null : facts,
        problem,
        isAsking,
        ask: () => void ask(),
    };
}

const tones: Record<BatchStatus, BadgeTone> = {
    draft: 'warning',
    approved: 'info',
    paid: 'success',
    cancelled: 'neutral',
};

export function BatchBadge({ status }: { status: BatchStatus }) {
    const { t } = useI18n();

    return (
        <Badge tone={tones[status]}>
            {t(`money_office.batch_state.${status}`)}
        </Badge>
    );
}
