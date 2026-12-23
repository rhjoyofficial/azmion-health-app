// The doctors on the home page (WB-01, plan-WP-10 decision 18, lead decision G1): hidden while there are none.
// Four stand in one row on a wide screen, two in a row below that; a phone shows the first two.
import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { Button } from '@/kit/actions/button';
import { DoctorCard } from '@/kit/display/doctor-card';
import type { DoctorCardData } from '@/kit/display/doctor-card';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';

/**
 * The look of the shared card in a list of the website: the cards of a row are one height, and the
 * link of the name covers the whole card, so a finger can land anywhere on it.
 */
export const doctorCardLink =
    'relative h-full transition-[border-color,box-shadow] hover:border-border-primary-subtle hover:shadow-raised motion-reduce:transition-none [&_:is(h2,h3,h4)_a]:after:absolute [&_:is(h2,h3,h4)_a]:after:inset-0 [&_:is(h2,h3,h4)_a]:after:rounded-md';

export function DoctorStrip({
    doctors,
    allHref,
}: {
    /** Each doctor with the finished address of the profile. */
    doctors: readonly { doctor: DoctorCardData; href: string }[];
    /** The doctor list: "See all doctors" beside the heading, under the cards on a phone. */
    allHref?: string;
}) {
    const { t } = useI18n();

    if (doctors.length === 0) {
        return null;
    }

    return (
        <section
            aria-labelledby="doctor-strip-heading"
            className="@container grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-10 max-md:gap-y-5"
        >
            <h2
                id="doctor-strip-heading"
                className="text-h1 text-text-primary max-md:col-span-2"
            >
                {t('site.doctors.strip_heading')}
            </h2>
            <ul className="col-span-2 row-start-2 grid gap-4 @min-[37rem]:grid-cols-2 @min-[68rem]:grid-cols-4 max-md:[&>li:nth-child(n+3)]:hidden">
                {doctors.map(({ doctor, href }) => (
                    <li key={doctor.id} className="min-w-0">
                        <DoctorCard
                            doctor={doctor}
                            href={href}
                            className={doctorCardLink}
                        />
                    </li>
                ))}
            </ul>
            {allHref === undefined ? null : (
                <Button
                    asChild
                    variant="secondary"
                    className="max-md:col-span-2 max-md:row-start-3"
                >
                    <Link href={allHref}>
                        {t('site.doctors.see_all')}
                        <Icon icon={ChevronRight} />
                    </Link>
                </Button>
            )}
        </section>
    );
}
