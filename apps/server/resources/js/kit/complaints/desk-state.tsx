// Where a complaint stands, for our own people.
import type { BadgeTone } from '@/kit/display/badge';
import { Badge } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
import type { ComplaintState } from '@/types/complaint-pages';

const TONES: Record<ComplaintState, BadgeTone> = {
    open: 'warning',
    acknowledged: 'info',
    investigating: 'info',
    escalated: 'danger',
    resolved: 'success',
    closed: 'neutral',
};

export function DeskState({ state }: { state: ComplaintState }) {
    const { t } = useI18n();

    return (
        <Badge tone={TONES[state]}>{t(`complaints_desk.state.${state}`)}</Badge>
    );
}
