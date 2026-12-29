// The medical lead reads a signed prescription and can cancel it (plan-WP-17 decisions 20 and 26). A supervisor has the same paper on the
// console (pages/console/office/prescription.tsx).
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import { OfficePaper } from '@/kit/rx/office-paper';
import type { RxOfficePageProps } from '@/types/prescriptions-pages';

export default function ReadPrescription(props: RxOfficePageProps) {
    const { t } = useI18n();

    return (
        <AdminPage
            title={t('rx_office.title', { number: props.number })}
            description={t('rx_office.description')}
            activeKey={null}
        >
            <OfficePaper {...props} />
        </AdminPage>
    );
}
