// SlotPreview: what a new plan would do to the times patients can book, before it is saved: how many come, how many go,
// and which consults stay although they stand outside the new hours.
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import type { SchedulePreviewAnswer } from '@/types/doctors-pages';
import { KeptConsults } from './kept-consults';

export function SlotPreview({ answer }: { answer: SchedulePreviewAnswer }) {
    const { t } = useI18n();
    const { timesAdded, timesRemoved, keptConsults } = answer;

    return (
        <div className="flex flex-col gap-3">
            {timesAdded === 0 && timesRemoved === 0 ? (
                <p>{t('schedule.preview.same')}</p>
            ) : (
                <ul className="flex flex-col gap-1 text-text-primary">
                    <li>{t('schedule.preview.added', { n: timesAdded })}</li>
                    <li>
                        {t('schedule.preview.removed', { n: timesRemoved })}
                    </li>
                </ul>
            )}
            {keptConsults.length === 0 ? null : (
                <Alert
                    tone="warning"
                    title={t('schedule.preview.kept', {
                        count: keptConsults.length,
                    })}
                >
                    <p>{t('schedule.kept.note')}</p>
                    <KeptConsults consults={keptConsults} />
                </Alert>
            )}
        </div>
    );
}
