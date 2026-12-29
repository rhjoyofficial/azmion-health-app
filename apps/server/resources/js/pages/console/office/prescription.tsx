// A supervisor reads a signed prescription after a written reason (plan-WP-17 decision 20). A supervisor is a doctor and works on the
// console. HEALTH DATA: the tab has one fixed word, and the words come only with the reason (kit/rx/office-paper.tsx).
import { Head } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { OfficePaper } from '@/kit/rx/office-paper';
import type { RxOfficePageProps } from '@/types/prescriptions-pages';

export default function OfficePrescription(props: RxOfficePageProps) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="console"
            title={t('rx_page.title')}
            activeKey="bookings"
        >
            <Head title={t('rx_page.title')} />
            <div className="mx-auto flex w-full max-w-[900px] flex-col gap-6">
                <header className="flex flex-col gap-2">
                    <h2 className="text-h2 wrap-anywhere text-text-primary">
                        {t('rx_office.title', { number: props.number })}
                    </h2>
                    <p className="text-body text-text-secondary">
                        {t('rx_office.description')}
                    </p>
                </header>
                <OfficePaper {...props} />
            </div>
        </AuthWorkArea>
    );
}
