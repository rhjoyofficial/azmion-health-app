// A dangerous value for the side of the patient (plan-WP-18 decision 36): the words of the medical lead, and who helps NOW. It stands
// on the page of the message and, at once, in the answer to a save when no doctor is on duty.
import { EmergencyBlock } from '@/kit/feedback/emergency';
import { Alert } from '@/kit/feedback/alert';
import { Helplines, Hospitals } from '@/kit/booking/help-now';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { ValueView } from '@/kit/vault/value-view';
import type { PatientAlert } from '@/types/vault-pages';

export function PatientAlertView({ alert }: { alert: PatientAlert }) {
    const { t } = useI18n();
    const format = useFormat();
    const { help } = alert;

    return (
        <div className="flex flex-col gap-4">
            {alert.message === null ? null : (
                <Alert tone="danger" title={alert.message}>
                    {t('vault_pages.alert.no_doctor')}
                </Alert>
            )}
            {alert.answeredAt === null ? null : (
                <Alert
                    tone="info"
                    title={t('vault_pages.alert.answered', {
                        date: format.dateTime(alert.answeredAt),
                    })}
                />
            )}
            <EmergencyBlock />
            <section
                aria-label={t('vault_pages.alert.value')}
                className="rounded-md border border-border-default bg-surface-card p-4"
            >
                <ValueView value={alert.value} />
            </section>
            {/* 999 stands on the button above already. */}
            <Helplines
                lines={help.helplines.filter(
                    (line) => line.number.trim() !== '999',
                )}
            />
            {help.hospitals.length === 0 ? null : (
                <Hospitals hospitals={help.hospitals} place={null} />
            )}
        </div>
    );
}
