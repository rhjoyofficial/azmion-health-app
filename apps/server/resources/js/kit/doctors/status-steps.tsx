// StatusSteps (plan-WP-11, group B; no Figma frame yet, built from the kit Timeline): how the status of a doctor or of an
// application moved, newest first. The words of a status are the shared ones. Who and why are optional: the page of a
// doctor never holds the name of a staff member, and the server leaves a reason out where the reader may not see it.
import { Timeline, TimelineItem } from '@/kit/display/timeline';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { DoctorStatus, IsoTime } from '@/types/doctors-pages';

export type StatusStep = {
    from: DoctorStatus | null;
    to: DoctorStatus;
    at: IsoTime;
    /** Left out: the line about who is not shown at all. Null: the doctor or the system. */
    by?: string | null;
    reason?: string | null;
};

export function StatusSteps({ steps }: { steps: StatusStep[] }) {
    const { t } = useI18n();
    const format = useFormat();
    const word = (status: DoctorStatus) => t(`doctors_common.status.${status}`);

    return (
        <Timeline label={t('doctors_admin.steps.label')}>
            {steps.map((step, index) => (
                <TimelineItem
                    key={`${step.at}-${index}`}
                    state={index === 0 ? 'current' : 'done'}
                    last={index === steps.length - 1}
                    title={
                        step.from === null
                            ? word(step.to)
                            : t('doctors_admin.steps.move', {
                                  from: word(step.from),
                                  to: word(step.to),
                              })
                    }
                    meta={[
                        format.dateTime(step.at),
                        step.by === undefined
                            ? null
                            : (step.by ?? t('doctors_admin.history.by_doctor')),
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                >
                    {step.reason ? (
                        <p className="text-body break-words whitespace-pre-line text-text-primary">
                            {t('doctors_admin.history.reason', {
                                reason: step.reason,
                            })}
                        </p>
                    ) : null}
                </TimelineItem>
            ))}
        </Timeline>
    );
}
