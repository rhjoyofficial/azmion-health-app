// The patient a duty doctor said yes to (plan-WP-12 decisions 39 and 40): whom to greet, the ticked danger signs, and the way to the
// form. The room of the call comes with WP-16. "Practice: end" stands here only on a machine of ours.
import { Link } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { Button } from '@/kit/actions/button';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { DutyPatient } from '@/types/queue-pages';

const WRAP = 'h-auto min-h-touch py-2 whitespace-normal max-sm:w-full';

export function PatientCard({
    patient,
    takesFocus,
    finishing,
    onFinish,
}: {
    patient: DutyPatient;
    /** The doctor said yes a moment ago: the button that had the focus is gone. */
    takesFocus: boolean;
    finishing: boolean;
    onFinish: (url: string) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const heading = useRef<HTMLHeadingElement>(null);
    const { finishUrl } = patient;

    useEffect(() => {
        if (takesFocus) {
            heading.current?.focus();
        }
    }, [takesFocus]);

    return (
        <section
            aria-labelledby="duty-patient"
            className="flex flex-col gap-5 rounded-lg border-2 border-border-strong bg-surface-card p-6 max-sm:p-4"
        >
            <div className="flex flex-col gap-1">
                <p className="text-label text-text-secondary">
                    {t('duty_desk.patient.title')}
                </p>
                <h2
                    id="duty-patient"
                    ref={heading}
                    tabIndex={-1}
                    className="text-h1 wrap-anywhere text-text-primary"
                >
                    {patient.name ?? t('duty_desk.patient.nameless')}
                </h2>
                <p className="text-body text-text-primary">
                    {t(`duty_desk.patient.mode.${patient.mode}`)},{' '}
                    {t(`duty_desk.patient.label.${patient.label}`)}
                </p>
                <p className="text-body text-text-secondary">
                    {t('duty_desk.patient.since', {
                        time: format.moment(patient.assignedAt),
                    })}
                </p>
            </div>
            {patient.signs.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('duty_desk.patient.no_signs')}
                </p>
            ) : (
                <div className="flex flex-col gap-2 rounded-md border-[1.5px] border-border-danger bg-surface-danger-subtle p-4">
                    <h3 className="flex items-center gap-2 text-body-strong text-text-danger">
                        <Icon icon={TriangleAlert} />
                        {t('duty_desk.patient.signs')}
                    </h3>
                    <ul className="flex list-disc flex-col gap-1 pl-6 text-body text-text-primary">
                        {patient.signs.map((sign) => (
                            <li key={sign}>{sign}</li>
                        ))}
                    </ul>
                </div>
            )}
            <div className="flex flex-wrap items-center gap-3">
                {patient.callUrl === null ? null : (
                    <Button asChild className={WRAP}>
                        {/* A page of its own: only its own answer allows the camera. */}
                        <a href={patient.callUrl}>
                            {t('duty_desk.patient.call')}
                        </a>
                    </Button>
                )}
                <Button
                    asChild
                    variant={patient.callUrl === null ? 'primary' : 'secondary'}
                    className={WRAP}
                >
                    <Link href={patient.bookingUrl}>
                        {t('duty_desk.patient.open')}
                    </Link>
                </Button>
                {finishUrl === null ? null : (
                    <Button
                        variant="secondary"
                        className={WRAP}
                        loading={finishing}
                        onClick={() => onFinish(finishUrl)}
                    >
                        {t('duty_desk.patient.finish')}
                    </Button>
                )}
            </div>
            {patient.callUrl === null ? (
                <p className="text-caption-regular text-text-secondary">
                    {t('duty_desk.patient.no_call')}
                </p>
            ) : null}
        </section>
    );
}
