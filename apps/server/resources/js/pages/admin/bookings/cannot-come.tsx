// DC-21 for the office, which acts for a doctor on the phone (plan-WP-19 decision 14).
import { CannotComeDesk } from '@/kit/booking/cannot-come';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { CannotComePage } from '@/types/booking-pages';

export default function OfficeCannotCome(props: CannotComePage) {
    const { t } = useI18n();

    return (
        <AdminPage
            title={t('booking_doctor_out.title')}
            activeKey="bookings"
            back={{
                href: props.backUrl,
                label: t('booking_doctor_out.back_admin'),
            }}
        >
            <CannotComeDesk {...props} />
        </AdminPage>
    );
}
