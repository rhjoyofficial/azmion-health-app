// ScheduledChanges (plan-WP-09 decision 5a): every scheduled change of one key, all scopes, with
// its time in Dhaka, who set it and what it does; "Cancel the scheduled change" only where the
// server gives a cancel URL (the user may edit the key). A cancel is its own fact on the server:
// the value never starts and never comes back by itself.
import { Badge } from '@/kit/display/badge';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import { useFormat } from '@/kit/i18n/hooks';
import type { ScheduledSettingChange, SettingType } from '@/types/admin-pages';
import { ValueView } from './value-view';

export function ScheduledChanges({
    changes,
    type,
    settingKey,
    onCancel,
}: {
    changes: ScheduledSettingChange[];
    type: SettingType;
    settingKey: string;
    onCancel: (change: ScheduledSettingChange) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();

    if (changes.length === 0) {
        return (
            <p className="text-body text-text-secondary">
                {t('admin_settings.scheduled.none')}
            </p>
        );
    }

    return (
        <ul className="flex flex-col divide-y divide-border-default">
            {changes.map((change) => (
                <li
                    key={change.changeId}
                    className="flex flex-wrap items-start justify-between gap-3 py-3"
                >
                    <div className="flex min-w-0 flex-col gap-1">
                        <p className="text-body-strong text-text-primary">
                            {t('admin_settings.scheduled_for', {
                                date: format.date(change.effectiveFrom),
                            })}{' '}
                            {t('admin_settings.scheduled.at', {
                                time: format.time(change.effectiveFrom),
                            })}
                        </p>
                        <p className="text-small text-text-secondary">
                            {change.scopeLabel
                                ? `${t(`admin_settings.scope.${change.scope}`)}: ${change.scopeLabel}`
                                : t('admin_settings.scope.global')}
                        </p>
                        {change.action === 'clear' ? (
                            <Badge tone="warning">
                                {t('admin_settings.scheduled.clear')}
                            </Badge>
                        ) : (
                            <ValueView
                                type={type}
                                value={change.value}
                                settingKey={settingKey}
                            />
                        )}
                        <p className="text-small text-text-secondary">
                            {t('admin_settings.scheduled.by', {
                                who: change.changedBy,
                            })}
                        </p>
                    </div>
                    {change.cancelUrl ? (
                        <Button
                            variant="secondary"
                            size="sm"
                            onClick={() => onCancel(change)}
                        >
                            {t('admin_settings.cancel_scheduled')}
                        </Button>
                    ) : null}
                </li>
            ))}
        </ul>
    );
}
