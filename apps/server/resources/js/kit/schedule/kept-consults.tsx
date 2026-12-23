// KeptConsults: the times a patient holds or has booked that no longer fit the hours (plan-WP-11 decision 35). Times
// only, never a word about the patient.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import type { KeptConsult } from '@/types/doctors-pages';
import { spanText } from './plan';

const FIRST = 10;

export function KeptConsults({ consults }: { consults: KeptConsult[] }) {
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
