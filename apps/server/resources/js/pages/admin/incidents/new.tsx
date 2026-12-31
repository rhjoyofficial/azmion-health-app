// "Something went wrong" in the admin panel (plan-WP-19 decision 26). The log of all incidents is WP-24.
import { useI18n } from '@/kit/i18n/i18n';
import { IncidentForm } from '@/kit/incidents/incident-form';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { IncidentFormPage } from '@/types/recording-pages';

export default function NewIncident(props: IncidentFormPage) {
    const { t } = useI18n();

    return (
        <AdminPage title={t('incident.title')}>
            <IncidentForm {...props} />
        </AdminPage>
    );
}
