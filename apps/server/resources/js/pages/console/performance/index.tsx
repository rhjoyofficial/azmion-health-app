// The own numbers of a doctor (DC-25, plan-WP-19 decision 25).
import { Head } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { DoctorNumbers } from '@/kit/doctor-numbers/numbers';
import { useI18n } from '@/kit/i18n/i18n';
import type { WorkNumbersPage } from '@/types/work-pages';

export default function Performance({ numbers }: WorkNumbersPage) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="console"
            title={t('work_numbers.title')}
            activeKey="performance"
        >
            <Head title={t('work_numbers.title')} />
            <div className="mx-auto w-full max-w-[900px] min-w-0">
                <DoctorNumbers numbers={numbers} />
            </div>
        </AuthWorkArea>
    );
}
