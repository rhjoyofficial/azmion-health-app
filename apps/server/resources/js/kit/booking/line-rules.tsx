// What comes back to whoever leaves the line for "a doctor now". There is no hour of a start to cancel "24 hours before", so the rules
// of an appointment never stand on such a booking.
import { formatShare } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { LineRules as Rules } from '@/types/booking-pages';

/** All of it in basis points. */
const ALL = 10000;

export function LineRules({ rules }: { rules: Rules }) {
    const { t, digits, grouping } = useI18n();
    const line = (when: 'before' | 'after' | 'no_doctor', bp: number) =>
        bp >= ALL
            ? t(`booking_mine.line_rules.${when}_all`)
            : bp === 0
              ? t(`booking_mine.line_rules.${when}_none`)
              : t(`booking_mine.line_rules.${when}_share`, {
                    percent: formatShare(bp, { digits, grouping }),
                });

    return (
        <div className="flex flex-col gap-2">
            <h3 className="text-body-strong text-text-primary">
                {t('booking_mine.line_rules.title')}
            </h3>
            <ul className="flex list-disc flex-col gap-1 pl-5 text-body text-text-primary">
                <li>{line('before', rules.beforeDoctorBp)}</li>
                <li>{line('after', rules.afterDoctorBp)}</li>
                <li>{line('no_doctor', rules.noDoctorBp)}</li>
            </ul>
        </div>
    );
}
