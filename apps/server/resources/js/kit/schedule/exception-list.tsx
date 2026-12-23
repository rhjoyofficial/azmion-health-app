// ExceptionList: the days off, breaks, extra hours and blocked times that are not over, soonest first. Only a row the
// reader may remove has a button (the server sends no address for the others).
import { Trash2 } from 'lucide-react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import type { PlanException, SpecialityChoice } from '@/types/doctors-pages';
import { spanText } from './plan';

const TONE = {
    leave: 'neutral',
    break: 'neutral',
    extra_hours: 'success',
    blocked: 'warning',
} as const;

export function ExceptionList({
    exceptions,
    specialities = [],
    onRemove,
}: {
    exceptions: PlanException[];
    /** Of the doctor, the main one first; extra hours name theirs when there is more than one. */
    specialities?: SpecialityChoice[];
    onRemove: (exception: PlanException) => void;
}) {
    const { t, locale, digits } = useI18n();

    if (exceptions.length === 0) {
        return (
            <StateBlock
                kind="empty"
                title={t('schedule.exceptions.empty.title')}
                message={t('schedule.exceptions.empty.message')}
            />
        );
    }

    return (
        <ul className="flex flex-col divide-y divide-border-default">
            {exceptions.map((exception) => {
                const span = spanText(
                    t,
                    digits,
                    exception.startsAt,
                    exception.endsAt,
                );

                // Without a word of it, extra hours are for the main one.
                const speciality =
                    exception.kind === 'extra_hours' && specialities.length > 1
                        ? specialities.find(
                              ({ id }) =>
                                  id ===
                                  (exception.specialityId ??
                                      specialities[0]?.id),
                          )
                        : undefined;

                return (
                    <li
                        key={exception.id}
                        className="flex flex-wrap items-start justify-between gap-3 py-3"
                    >
                        <div className="flex min-w-0 flex-1 flex-col items-start gap-1">
                            <Badge tone={TONE[exception.kind]}>
                                {t(`schedule.kind.${exception.kind}`)}
                            </Badge>
                            <span className="text-body text-text-primary">
                                {span}
                            </span>
                            {exception.slotMinutes === null ? null : (
                                <span className="text-caption-regular text-text-secondary">
                                    {t('schedule.block.minutes', {
                                        n: exception.slotMinutes,
                                    })}
                                    {', '}
                                    {(exception.modes ?? [])
                                        .map((mode) =>
                                            t(`schedule.mode.${mode}`),
                                        )
                                        .join(', ')}
                                    {speciality
                                        ? `, ${speciality.name[locale]}`
                                        : null}
                                </span>
                            )}
                            {exception.note ? (
                                <span className="text-caption-regular break-words whitespace-pre-line text-text-secondary">
                                    {exception.note}
                                </span>
                            ) : null}
                        </div>
                        {exception.removeUrl ? (
                            <Button
                                variant="ghost"
                                size="sm"
                                icon={Trash2}
                                aria-label={t('schedule.exceptions.remove_of', {
                                    kind: t(`schedule.kind.${exception.kind}`),
                                    span,
                                })}
                                onClick={() => onRemove(exception)}
                            >
                                {t('schedule.exceptions.remove')}
                            </Button>
                        ) : null}
                    </li>
                );
            })}
        </ul>
    );
}
