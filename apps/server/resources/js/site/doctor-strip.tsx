// The doctors on the home page (plan-WP-10 decision 18): hidden while there are none. A stub of round
// 1 with its final props, so that the home page can be built beside it; E2 replaces the body.
import { DoctorCard } from '@/kit/display/doctor-card';
import type { DoctorCardData } from '@/kit/display/doctor-card';
import { useI18n } from '@/kit/i18n/i18n';

export function DoctorStrip({
    doctors,
}: {
    /** Each doctor with the finished address of the profile. */
    doctors: readonly { doctor: DoctorCardData; href: string }[];
}) {
    const { t } = useI18n();

    if (doctors.length === 0) {
        return null;
    }

    return (
        <section className="flex flex-col gap-4">
            <h2 className="text-h1 text-text-primary">
                {t('site.doctors.strip_heading')}
            </h2>
            <ul className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                {doctors.map(({ doctor, href }) => (
                    <li key={doctor.id} className="min-w-0">
                        <DoctorCard doctor={doctor} href={href} />
                    </li>
                ))}
            </ul>
        </section>
    );
}
