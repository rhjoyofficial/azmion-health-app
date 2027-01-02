// One service, or one part of the backups: its name, how it is in words, since when, and what it answered.
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { ServiceState } from '../types';

const tones: Record<ServiceState, BadgeTone> = {
    well: 'success',
    once: 'warning',
    red: 'danger',
    unknown: 'neutral',
};

export function StateLine({
    service,
    state,
    since,
    more,
    detail = null,
}: {
    service: string;
    state: ServiceState;
    since: string | null;
    more?: string;
    detail?: string | null;
}) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <li className="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
            <div className="flex min-w-0 flex-col gap-1">
                <span className="text-label break-words text-text-primary">
                    {t(`admin_system.service.${service}`)}
                </span>
                {more === undefined ? null : (
                    <span className="text-small text-text-secondary">
                        {more}
                    </span>
                )}
                {detail === null ? null : (
                    <span
                        dir="ltr"
                        lang="en"
                        className="text-small break-words text-text-secondary"
                    >
                        {detail}
                    </span>
                )}
            </div>
            <div className="flex shrink-0 flex-col items-start gap-1 sm:items-end">
                <Badge tone={tones[state]}>
                    {t(`admin_system.state.${state}`)}
                </Badge>
                {since === null ? null : (
                    <span className="text-small text-text-secondary">
                        {t('admin_system.since', {
                            when: format.dateTime(since),
                        })}
                    </span>
                )}
            </div>
        </li>
    );
}
