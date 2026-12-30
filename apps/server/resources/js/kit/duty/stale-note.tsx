// Two questions to the server got no answer: the page says that it may be old, and keeps asking.
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';

export function StaleNote({ onAsk }: { onAsk: () => void }) {
    const { t } = useI18n();

    return (
        <Alert tone="warning" announce title={t('duty_desk.stale.title')}>
            <p>{t('duty_desk.stale.body')}</p>
            <Button variant="secondary" className="mt-3" onClick={onAsk}>
                {t('duty_desk.stale.again')}
            </Button>
        </Alert>
    );
}
