// What the pages of the office about calls share: a state, a quality and a length of time in words.
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    OfficeConsultStatus,
    OfficeQuality,
} from '@/types/consults-office-pages';

const states: Record<OfficeConsultStatus, BadgeTone> = {
    pending_payment: 'neutral',
    waiting: 'info',
    in_progress: 'success',
    interrupted: 'warning',
    ended: 'neutral',
    closed: 'neutral',
    cancelled: 'neutral',
};

const qualities: Record<OfficeQuality, BadgeTone> = {
    excellent: 'success',
    good: 'success',
    poor: 'warning',
    lost: 'danger',
};

export function ConsultState({ status }: { status: OfficeConsultStatus }) {
    const { t } = useI18n();

    return (
        <Badge tone={states[status]}>{t(`call_office.status.${status}`)}</Badge>
    );
}

export function QualityWord({ quality }: { quality: OfficeQuality | null }) {
    const { t } = useI18n();

    return quality === null ? (
        <span>{t('call_office.none')}</span>
    ) : (
        <Badge tone={qualities[quality]}>
            {t(`call_office.quality.${quality}`)}
        </Badge>
    );
}

/** "12 min 30 s". */
export function useLength() {
    const { t } = useI18n();
    const { number } = useFormat();

    return (seconds: number) =>
        seconds < 60
            ? t('call_office.seconds', { seconds: number(seconds) })
            : t('call_office.minutes', {
                  minutes: number(Math.floor(seconds / 60)),
                  seconds: number(seconds % 60),
              });
}
