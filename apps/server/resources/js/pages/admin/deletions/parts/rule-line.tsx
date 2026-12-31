// One rule of the nightly deletion: how long it keeps, what the next night takes, how the last night went.
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { DeletionRule, DeletionRun } from '../types';

const tones: Record<DeletionRun['status'], BadgeTone> = {
    counted: 'neutral',
    running: 'neutral',
    done: 'success',
    stopped: 'warning',
    failed: 'danger',
};

export function RuleLine({
    rule,
    onRelease,
}: {
    rule: DeletionRule;
    onRelease: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const name = t(`admin_deletions.rule.${rule.rule}`);
    const last = rule.last;

    return (
        <li className="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
            <div className="flex min-w-0 flex-col gap-1">
                <span className="text-label break-words text-text-primary">
                    {name}
                </span>
                <span className="text-small text-text-secondary">
                    {t(`admin_deletions.keeps.${rule.unit}`, {
                        count: format.number(rule.keeps),
                    })}
                </span>
                <span className="text-small text-text-secondary">
                    {t('admin_deletions.next', {
                        due: format.number(rule.dueNext),
                        held: format.number(rule.heldNext),
                    })}
                </span>
                {last?.releasedAt ? (
                    <span className="text-small break-words text-text-secondary">
                        {t('admin_deletions.released', {
                            who: last.releasedByName ?? t('admin_common.none'),
                            when: format.dateTime(last.releasedAt),
                            reason: last.releaseReason ?? '',
                        })}
                    </span>
                ) : null}
            </div>
            <div className="flex shrink-0 flex-col items-start gap-1 sm:items-end">
                {last === null ? (
                    <Badge tone="neutral">
                        {t('admin_deletions.status.never')}
                    </Badge>
                ) : (
                    <>
                        <Badge tone={tones[last.status]}>
                            {t(`admin_deletions.status.${last.status}`)}
                        </Badge>
                        <span className="text-small text-text-secondary">
                            {t('admin_deletions.last', {
                                when: format.dateTime(last.startedAt),
                                deleted: format.number(last.deleted),
                                due: format.number(last.due),
                            })}
                        </span>
                        {last.reason === null ? null : (
                            <span className="text-small text-text-secondary">
                                {t(`admin_deletions.reason.${last.reason}`)}
                            </span>
                        )}
                    </>
                )}
                {last?.releaseUrl ? (
                    <Button
                        variant="secondary"
                        size="sm"
                        onClick={onRelease}
                        aria-label={t('admin_deletions.release.of', { name })}
                    >
                        {t('admin_deletions.release.button')}
                    </Button>
                ) : null}
            </div>
        </li>
    );
}
