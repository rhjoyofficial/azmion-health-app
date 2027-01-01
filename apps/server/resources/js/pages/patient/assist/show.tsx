// Who helps this patient now, and the button that ends it (plan-WP-24 decision 22). The notice "a health worker is helping
// now" leads here. Nothing is asked twice: ending it harms nobody, and the patient can let the worker help again with a code.
import { Head } from '@inertiajs/react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { ActingForPersonBar } from '@/kit/accounts/acting-for-bar';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { LostLine } from '@/kit/booking/lost-line';
import { useSend } from '@/kit/booking/use-send';
import { OtherErrors } from '@/kit/forms/other-errors';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { AssistShowPageProps } from '@/types/assist-pages';

export default function AssistShow({
    helper,
    personName,
    startedAt,
    endsAt,
    isOpen,
    endUrl,
}: AssistShowPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { busy, lost, errors, send } = useSend();
    const title = t('assist.patient.title');

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="bookings"
            actingFor={
                personName === null ? null : (
                    <ActingForPersonBar name={personName} />
                )
            }
        >
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <AccountCard
                    title={t(
                        isOpen
                            ? 'assist.patient.helps_now'
                            : 'assist.patient.ended',
                        { name: helper },
                    )}
                >
                    <p role="status" className="text-body text-text-primary">
                        {t(
                            isOpen
                                ? 'assist.patient.until'
                                : 'assist.patient.ended_at',
                            {
                                from: format.dateTime(startedAt),
                                to: format.dateTime(endsAt),
                            },
                        )}
                    </p>
                    <p className="text-body text-text-secondary">
                        {t('assist.patient.may')}
                    </p>
                    <p className="text-body text-text-secondary">
                        {t('assist.patient.may_not')}
                    </p>
                    <OtherErrors errors={errors} fields={[]} />
                    <LostLine lost={lost} what="try_again" />
                    {endUrl === null ? null : (
                        <Button
                            variant="danger"
                            className={`${wrapButton} self-start`}
                            loading={busy}
                            onClick={() => send('post', endUrl, {})}
                        >
                            {t('assist.patient.end')}
                        </Button>
                    )}
                </AccountCard>
            </div>
        </AuthWorkArea>
    );
}
