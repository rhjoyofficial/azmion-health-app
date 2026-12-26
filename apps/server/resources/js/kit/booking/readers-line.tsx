// "Karim can read this too": one line above the form and the recorder, only for the person and a manager of the family.
import { Eye } from 'lucide-react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { OtherReaders } from '@/types/booking-pages';

export function ReadersLine({ readers }: { readers: OtherReaders | null }) {
    const { t, locale } = useI18n();

    if (readers === null || readers.names.length === 0) {
        return null;
    }

    const names = new Intl.ListFormat(locale, { type: 'conjunction' }).format(
        readers.names,
    );

    return (
        <p className="flex items-start gap-2 text-small text-text-secondary">
            <Icon icon={Eye} size="sm" className="mt-0.5 shrink-0" />
            <span className="min-w-0 break-words">
                {readers.personName === null
                    ? t('booking_steps.readers_nameless', { names })
                    : t('booking.readers.line', {
                          names,
                          person: readers.personName,
                      })}
            </span>
        </p>
    );
}
