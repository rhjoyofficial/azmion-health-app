// Layout demo page (owned by group N, plan-WP-06): replace with the Patient layout in the chosen state.
import { useI18n } from '@/kit/i18n/i18n';

export default function PatientLayoutDemo({ state }: { state: string }) {
    const { t } = useI18n();

    return (
        <main id="main" className="p-6 text-body">
            {t('dev.layout.placeholder', { name: 'patient', state })}
        </main>
    );
}
