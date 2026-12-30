// The numbers of one doctor for the office (plan-WP-19 decision 25): the same page the doctor has.
import { DoctorNumbers } from '@/kit/doctor-numbers/numbers';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { AdminDoctorNumbersPage } from '@/types/work-pages';

export default function DoctorPerformance({
    name,
    back,
    numbers,
}: AdminDoctorNumbersPage) {
    const { t } = useI18n();

    return (
        <AdminPage
            title={t('work_numbers.of', { name })}
            back={{ href: back, label: t('work_numbers.back') }}
        >
            <DoctorNumbers numbers={numbers} />
        </AdminPage>
    );
}
