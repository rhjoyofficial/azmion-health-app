// What the list and the page of a referral say alike.
import { Badge } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { ReferralFacts, ReferralState } from '@/types/booking-pages';

const TONES = {
    waiting: 'warning',
    agreed: 'info',
    booked: 'success',
    declined: 'neutral',
    expired: 'neutral',
} as const;

export function ReferralBadge({ state }: { state: ReferralState }) {
    const { t } = useI18n();

    return (
        <Badge tone={TONES[state]} className="self-start">
            {t(`referrals.state.${state}`)}
        </Badge>
    );
}

export function ReferralFactsList({ referral }: { referral: ReferralFacts }) {
    const { t } = useI18n();
    const format = useFormat();
    const isOpen = referral.state === 'waiting' || referral.state === 'agreed';
    const facts: [string, string][] = [
        [t('referrals.from'), referral.from ?? t('referrals.doctor_gone')],
        [
            t('referrals.to'),
            referral.toSpeciality === null
                ? (referral.toDoctor ?? t('referrals.doctor_gone'))
                : t('referrals.any_doctor', {
                      speciality: referral.toSpeciality,
                  }),
        ],
        [t('referrals.asked_at'), format.date(referral.askedAt)],
    ];

    if (isOpen) {
        facts.push([t('referrals.until'), format.dateTime(referral.until)]);
    }

    return (
        <dl className="flex flex-col gap-3">
            {facts.map(([label, value]) => (
                <div key={label} className="flex flex-col gap-1">
                    <dt className="text-label text-text-secondary">{label}</dt>
                    <dd className="text-body wrap-anywhere text-text-primary">
                        {value}
                    </dd>
                </div>
            ))}
        </dl>
    );
}
