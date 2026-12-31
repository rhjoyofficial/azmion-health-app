// Where an alert stands, in words and an icon (plan-WP-18 decision 32). The words "the app reached nobody" stand before everything
// else: then only a call can reach the patient.
import {
    BellRing,
    CircleCheck,
    PhoneMissed,
    Stethoscope,
    TriangleAlert,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
import type { AlertState } from '@/types/vault-pages';

const looks: Record<AlertState, { tone: BadgeTone; icon: LucideIcon }> = {
    waiting: { tone: 'warning', icon: BellRing },
    escalated: { tone: 'danger', icon: TriangleAlert },
    taken: { tone: 'info', icon: Stethoscope },
    taken_late: { tone: 'info', icon: Stethoscope },
    not_reached: { tone: 'danger', icon: PhoneMissed },
    closed: { tone: 'success', icon: CircleCheck },
};

export function AlertStateLine({
    state,
    secondsLeft,
    isNobodyTold,
}: {
    state: AlertState;
    secondsLeft: number | null;
    isNobodyTold: boolean;
}) {
    const { t } = useI18n();

    return (
        <p className="flex flex-wrap items-center gap-2">
            {isNobodyTold ? (
                <Badge tone="danger" icon={TriangleAlert}>
                    {t('console_vault.alerts.nobody_told')}
                </Badge>
            ) : null}
            <Badge tone={looks[state].tone} icon={looks[state].icon}>
                {t(`console_vault.alerts.state.${state}`)}
            </Badge>
            {secondsLeft === null ? null : (
                <span className="text-body-strong text-text-primary tabular-nums">
                    {t('console_vault.alerts.left', {
                        count: Math.ceil(secondsLeft / 60),
                    })}
                </span>
            )}
        </p>
    );
}
