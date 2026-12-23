// AD-12, tab "schedule" (plan-WP-11 decision 39). Owner: group D. The weekly plan and its exceptions, edited by staff with
// a reason; the doctor is told of every change.
import { useI18n } from '@/kit/i18n/i18n';
import { useAdminRun } from '@/kit/layouts/admin-page';
import { ScheduleEditor } from '@/kit/schedule/schedule-editor';
import type { DoctorTabProps } from './registry';

export default function ScheduleTab({ data }: DoctorTabProps<'schedule'>) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();

    return (
        <div className="flex flex-col gap-4 pt-4">
            <p className="text-body text-text-secondary">
                {t('schedule.staff.note')}
            </p>
            <ScheduleEditor
                plan={data.plan}
                actions={data.actions}
                isStaff
                run={run}
            />
            {dialog}
        </div>
    );
}
