// DC-21 for the doctor of the booking and for the supervisor of a running shift. The desk itself is shared with the office.
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { CannotComeDesk } from '@/kit/booking/cannot-come';
import { useI18n } from '@/kit/i18n/i18n';
import type { CannotComePage } from '@/types/booking-pages';

export default function ConsoleCannotCome(props: CannotComePage) {
    const { t } = useI18n();
    const title = t('booking_doctor_out.title');

    return (
        <AuthWorkArea surface="console" title={title} activeKey="bookings">
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-[900px] min-w-0 flex-col gap-6">
                <Link
                    href={props.backUrl}
                    className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                >
                    <ArrowLeft aria-hidden className="size-4" />
                    {t('booking_doctor_out.back_console')}
                </Link>
                <CannotComeDesk {...props} />
            </div>
        </AuthWorkArea>
    );
}
