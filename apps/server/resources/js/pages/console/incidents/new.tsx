// "Something went wrong" on the console (DC-20, plan-WP-19 decision 26).
import { Head } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { IncidentForm, OwnReports } from '@/kit/incidents/incident-form';
import type { IncidentFormPage } from '@/types/recording-pages';

export default function NewIncident(props: IncidentFormPage) {
    const { t } = useI18n();
    const title = t('incident.title');

    return (
        <AuthWorkArea surface="console" title={title} activeKey="incident">
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <IncidentForm {...props} />
                <OwnReports reports={props.reports} />
            </div>
        </AuthWorkArea>
    );
}
