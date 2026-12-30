// "The doctor cannot come" (plan-WP-19, DC-21) for the office, in the real browser: every look.
import { everyLook } from '@/kit/test/every-look';
import { cannotCome, waiting } from '@/pages/console/bookings/samples';
import AdminCannotCome from './cannot-come';
import { onePage } from './samples';
import OfficeBooking from './show';

everyLook({
    'AD-15-cannot-come': {
        url: '/admin/bookings/b-2/pass-doctors',
        node: (
            <AdminCannotCome {...cannotCome} doctor={waiting.offer!.doctor} />
        ),
    },
    'AD-15-doctor-out': {
        url: '/admin/bookings/b-2',
        node: (
            <OfficeBooking
                {...onePage}
                cannotComeUrl="/admin/bookings/b-2/pass-doctors"
            />
        ),
    },
});
