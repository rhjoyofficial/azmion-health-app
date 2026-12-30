// Where a complaint stands, as the person who filed it sees it.
import type { BadgeTone } from '@/kit/display/badge';
import { Badge } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
import type { OwnComplaintState } from '@/types/complaint-pages';

const TONES: Record<OwnComplaintState, BadgeTone> = {
    received: 'warning',
    in_review: 'info',
    closed: 'success',
};

export function OwnState({ state }: { state: OwnComplaintState }) {
    const { t } = useI18n();

    return <Badge tone={TONES[state]}>{t(`complaints.state.${state}`)}</Badge>;
}
