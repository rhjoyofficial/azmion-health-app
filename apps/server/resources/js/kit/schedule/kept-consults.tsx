// KeptConsults: the times a patient holds or has booked that no longer fit the hours (plan-WP-11 decision 35). Times
// only, never a word about the patient.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import type { KeptConsult } from '@/types/doctors-pages';
import { spanText } from './plan';

const FIRST = 10;

/** What becomes of them, said by the cause: what the patient was told, the reader is told too (plan-WP-12 decision 31). */
export function KeptByCause({
    consults,
    isStaff = false,
}: {
    consults: KeptConsult[];
    isStaff?: boolean;
}) {
    const { t } = useI18n();
    const out = consults.filter((consult) => consult.cannotCome);
    const stay = consults.filter((consult) => !consult.cannotCome);

    return (
        <>
            {out.length > 0 ? (
                <>
                    <p>
                        {t(
                            isStaff
                                ? 'schedule.kept.out'
                                : 'schedule.kept.out_own',
                        )}
                    </p>
                    <KeptConsults consults={out} />
                </>
            ) : null}
            {stay.length > 0 ? (
                <>
                    <p>{t('schedule.kept.note')}</p>
                    <KeptConsults consults={stay} />
                </>
            ) : null}
        </>
    );
}

function KeptConsults({ consults }: { consults: KeptConsult[] }) {
    const { t, digits } = useI18n();
    const [isLong, setIsLong] = useState(false);
    const shown = isLong ? consults : consults.slice(0, FIRST);

    return (
        <div className="flex flex-col items-start gap-1">
            <ul className="flex list-disc flex-col gap-1 pl-5">
                {shown.map((consult) => (
                    <li key={consult.startsAt}>
                        {spanText(t, digits, consult.startsAt, consult.endsAt)}
                        {', '}
                        {t(`schedule.kept.${consult.status}`)}
                    </li>
                ))}
            </ul>
            {shown.length < consults.length ? (
                <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => setIsLong(true)}
                >
                    {t('schedule.kept.show_all', { n: consults.length })}
                </Button>
            ) : null}
        </div>
    );
}
