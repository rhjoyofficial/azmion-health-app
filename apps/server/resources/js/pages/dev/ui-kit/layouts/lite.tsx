// Layout demo page (owned by group N, plan-WP-06): replace with the Lite layout in the chosen state.
import { useI18n } from '@/kit/i18n/i18n';

export default function LiteLayoutDemo({ state }: { state: string }) {
    const { t } = useI18n();

    return (
        <main id="main" className="p-6 text-body">
            {t('dev.layout.placeholder', { name: 'lite', state })}
        </main>
    );
}
