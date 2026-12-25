// "No connection": the write may or may not have arrived, and what was typed is still here.
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';

export function LostLine({ shown, words }: { shown: boolean; words: string }) {
    const { t } = useI18n();

    return shown ? (
        <Alert tone="danger" announce title={t('booking_steps.lost.title')}>
            {words}
        </Alert>
    ) : null;
}
