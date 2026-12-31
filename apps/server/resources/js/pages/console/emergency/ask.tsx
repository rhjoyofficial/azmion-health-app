// Emergency access, the question (plan-WP-19 decision 22): a doctor on duty says why the record is needed now, confirms with the second
// step, and the record opens for some minutes. The page says beforehand who is told, so that nobody opens one by habit.
import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { useAccountRun, useBusy } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import {
    ProblemAlert,
    problemOfPage,
    usePageErrors,
} from '@/kit/auth/code-step';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import type { EmergencyAskPage } from '@/types/work-pages';

export default function AskEmergencyAccess(props: EmergencyAskPage) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { busy, send } = useBusy(run);
    const [reason, setReason] = useState('');
    const [isShort, setShort] = useState(false);
    const title = t('work_emergency.title');

    const open = () => {
        const tooShort = Array.from(reason.trim()).length < props.reasonMin;
        setShort(tooShort);

        if (!tooShort) {
            send({
                method: 'post',
                url: props.openUrl,
                data: {
                    place: props.place,
                    place_id: props.placeId,
                    reason: reason.trim(),
                },
            });
        }
    };

    return (
        <AuthWorkArea surface="console" title={title} activeKey="duty">
            <Head title={title} />
            <form
                className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6"
                onSubmit={(event) => {
                    event.preventDefault();
                    open();
                }}
            >
                <ProblemAlert
                    problem={problemOfPage(props.problem)}
                    surface="console"
                />
                {errors.form === undefined ? null : (
                    <Alert tone="danger" title={errors.form} announce />
                )}
                <Alert
                    tone="warning"
                    title={t('work_emergency.for_what', {
                        minutes: props.minutes,
                    })}
                >
                    {t('work_emergency.who_is_told')}
                </Alert>
                <FormField
                    id="emergency-reason"
                    label={t('work_emergency.reason')}
                    hint={t('work_emergency.reason_hint', {
                        count: props.reasonMin,
                    })}
                    error={
                        isShort
                            ? t('work_emergency.reason_short', {
                                  count: props.reasonMin,
                              })
                            : errors.reason
                    }
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            value={reason}
                            maxLength={props.reasonMax}
                            onChange={(event) => {
                                setReason(event.target.value);
                                setShort(false);
                            }}
                        />
                    )}
                </FormField>
                <Button type="submit" loading={busy} className="self-start">
                    {t('work_emergency.open')}
                </Button>
            </form>
            {dialog}
        </AuthWorkArea>
    );
}
