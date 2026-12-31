// The doctor writes, checks and signs the prescription of one consult (plan-WP-17). HEALTH DATA: the title of the tab is one fixed word,
// and what is not saved lives in the memory of this page only. The same writing is one part of the workspace (pages/console/work).
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { LeaveGuard } from '@/kit/booking/leave-guard';
import { Badge } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
import { RxWork } from '@/kit/rx/writing';
import type { RxWritingPage } from '@/types/prescriptions-pages';

const again = (done: () => void) => router.reload({ onSuccess: done });
const askPatient = () => router.reload({ only: ['patient'] });

export default function WritePrescription(props: RxWritingPage) {
    const { t } = useI18n();
    const { consult, patient } = props;

    return (
        <AuthWorkArea
            surface="console"
            title={t('rx_page.title')}
            activeKey="bookings"
        >
            <Head title={t('rx_page.title')} />
            <LeaveGuard
                words={{
                    title: t('rx_page.leave.title'),
                    stay: t('rx_page.leave.stay'),
                    go: t('rx_page.leave.go'),
                    lost: () => t('rx_page.leave.lost'),
                }}
            >
                <div className="mx-auto flex w-full max-w-[900px] flex-col gap-6">
                    <Link
                        href={props.actions.back}
                        className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                    >
                        <ArrowLeft aria-hidden className="size-4" />
                        {t('rx_page.back')}
                    </Link>
                    <header className="flex flex-col gap-2">
                        <h2 className="text-h2 wrap-anywhere text-text-primary">
                            {patient.name}
                        </h2>
                        <p className="text-body text-text-primary">
                            {[
                                patient.age === null
                                    ? null
                                    : t('rx_page.words.age', {
                                          n: patient.age,
                                      }),
                                patient.sex === null
                                    ? null
                                    : t(
                                          `booking_office.own.sex.${patient.sex}`,
                                      ),
                            ]
                                .filter(Boolean)
                                .join(', ')}
                        </p>
                        <div className="flex flex-wrap gap-2">
                            <Badge tone="neutral">
                                {t(`booking.mode.${consult.mode}`)}
                            </Badge>
                            <Badge tone="neutral">
                                {t(`booking.label.${consult.label}`)}
                            </Badge>
                        </div>
                    </header>
                    <RxWork
                        page={props}
                        onAgain={again}
                        onPatient={askPatient}
                    />
                </div>
            </LeaveGuard>
        </AuthWorkArea>
    );
}
