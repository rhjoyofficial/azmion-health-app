// AD-12, the card "status" (plan-WP-11). Owner: group B. Suspend, take back, hide, mark as left (decision 23).
// The server names the steps that can be done now; the card offers those and no other.
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { PATCH, RestOfErrors } from '@/kit/doctors/form-parts';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, useAdminRun } from '@/kit/layouts/admin-page';
import type { DoctorShowPageProps } from '@/types/doctors-pages';

type StatusData = NonNullable<DoctorShowPageProps['status']>;
type Step = StatusData['allowed'][number];

/** The steps that take work away from the doctor: a red button in the dialog. */
const TAKES_AWAY: readonly Step[] = ['suspend', 'mark_left'];

export default function StatusCard({
    data,
    page,
}: {
    data: StatusData;
    page: DoctorShowPageProps;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    // The step and the version it was chosen on are one: what came later must be seen before it is changed.
    const [chosen, setChosen] = useState<{
        step: Step;
        version: string;
    } | null>(null);
    const [isBusy, setIsBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const supervises = data.supervisedShifts;
    const close = () => setChosen(null);

    const send = (reason?: string) => {
        if (chosen === null) {
            return;
        }

        setIsBusy(true);
        run(
            {
                method: PATCH,
                url: data.save.url,
                data: {
                    action: chosen.step,
                    reason,
                    version: chosen.version,
                },
            },
            {
                onSuccess: close,
                onDeferred: close,
                onError: (refused) => {
                    close();
                    setErrors(refused);
                },
                onFinish: () => setIsBusy(false),
            },
        );
    };

    return (
        <AdminCard title={t('doctors_admin.status.title')}>
            <RestOfErrors errors={errors} />
            {supervises.length === 0 ? null : (
                <Alert
                    tone="warning"
                    title={t('doctors_admin.status.supervises.title')}
                >
                    <p>{t('doctors_admin.status.supervises.body')}</p>
                    <ul className="flex flex-col gap-1">
                        {supervises.map((shift) => (
                            <li
                                key={shift.id}
                                className="flex flex-wrap items-center gap-x-3"
                            >
                                {t('doctors_admin.status.shift', {
                                    date: format.date(shift.startsAt),
                                    from: format.time(shift.startsAt),
                                    to: format.time(shift.endsAt),
                                })}
                                {shift.rosterUrl === null ? null : (
                                    <Link
                                        href={shift.rosterUrl}
                                        className="text-text-link underline underline-offset-4"
                                    >
                                        {t('doctors_admin.status.shift.open')}
                                    </Link>
                                )}
                            </li>
                        ))}
                    </ul>
                </Alert>
            )}
            {data.allowed.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('doctors_admin.status.left')}
                </p>
            ) : (
                <div className="flex flex-wrap gap-3">
                    {data.allowed.map((step) => (
                        <Button
                            key={step}
                            variant="secondary"
                            disabled={
                                step === 'mark_left' && supervises.length > 0
                            }
                            onClick={() => {
                                setErrors({});
                                setChosen({ step, version: page.version });
                            }}
                        >
                            {t(`doctors_admin.status.${step}`)}
                        </Button>
                    ))}
                </div>
            )}
            {chosen === null ? null : (
                <ConfirmDialog
                    open
                    onOpenChange={(next) => (next ? undefined : close())}
                    title={t(`doctors_admin.status.${chosen.step}.title`, {
                        name: page.doctor.name,
                    })}
                    description={t(`doctors_admin.status.${chosen.step}.body`)}
                    confirmLabel={t(`doctors_admin.status.${chosen.step}`)}
                    tone={
                        TAKES_AWAY.includes(chosen.step) ? 'danger' : 'confirm'
                    }
                    reasonRequired={{ minLength: 1, maxLength: 500 }}
                    busy={isBusy}
                    onConfirm={send}
                />
            )}
            {dialog}
        </AdminCard>
    );
}
