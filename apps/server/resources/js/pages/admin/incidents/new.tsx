// "Something went wrong" in the admin panel (plan-WP-19 decision 26).
import { useI18n } from '@/kit/i18n/i18n';
import { IncidentForm, OwnReports } from '@/kit/incidents/incident-form';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { IncidentFormPage } from '@/types/recording-pages';

export default function NewIncident(props: IncidentFormPage) {
    const { t } = useI18n();

    return (
        <AdminPage title={t('incident.title')}>
            <IncidentForm {...props} />
            <OwnReports reports={props.reports} />
        </AdminPage>
    );
}
