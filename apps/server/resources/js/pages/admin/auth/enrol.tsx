// The enrol gate of a staff account (plan-WP-07 decisions 13, 15, 23, R7): choose the second step.
// The staff PIN is the default; an authenticator app shows its QR and secret (from the server),
// then one code confirms it. Choosing the app when no enrolment is open asks the server to start
// one (POST { method: 'totp' } without a code); the page comes back with `totp` filled.
import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import {
    AuthFrame,
    ProblemAlert,
    useAuthSubmit,
    usePageErrors,
} from '@/kit/auth/code-step';
import { TotpEnrolmentPanel } from '@/kit/auth/recovery-codes';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { RadioGroup } from '@/kit/forms/radio-group';
import { useI18n } from '@/kit/i18n/i18n';
import type { EnrolPageProps, SecondStepMethod } from '@/types/auth-pages';

export default function AdminEnrol(props: EnrolPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, submit, submits } = useAuthSubmit();
    const [method, setMethod] = useState<SecondStepMethod>(
        props.totp ? 'totp' : 'pin',
    );

    return (
        <>
            <Head title={t('auth.enrol.title')} />
            <AuthFrame
                surface={props.surface}
                title={t('auth.enrol.title')}
                description={t('auth.enrol.body')}
            >
                <ProblemAlert problem={props.problem} surface={props.surface} />
                <ErrorSummary
                    errors={errors}
                    focusKey={submits}
                    fieldIds={{ code: 'totp-confirm-code' }}
                />
                <RadioGroup
                    label={t('auth.enrol.method_label')}
                    value={method}
                    onChange={setMethod}
                    options={[
                        {
                            value: 'pin',
                            label: t('auth.enrol.method_pin'),
                            hint: t('auth.enrol.method_pin_hint'),
                        },
                        {
                            value: 'totp',
                            label: t('auth.enrol.method_totp'),
                            hint: t('auth.enrol.method_totp_hint'),
                        },
                    ]}
                />
                {method === 'pin' ? (
                    <Button
                        block
                        loading={busy}
                        onClick={() =>
                            submit(props.actions.submit, { method: 'pin' })
                        }
                    >
                        {t('auth.enrol.use_pin')}
                    </Button>
                ) : props.totp ? (
                    <TotpEnrolmentPanel
                        totp={props.totp}
                        headingLevel={2}
                        busy={busy}
                        error={errors.code}
                        onConfirm={(code) =>
                            submit(props.actions.submit, {
                                method: 'totp',
                                code,
                            })
                        }
                    />
                ) : (
                    <Button
                        block
                        loading={busy}
                        onClick={() =>
                            submit(props.actions.submit, { method: 'totp' })
                        }
                    >
                        {t('auth.totp.start')}
                    </Button>
                )}
                <Button
                    variant="secondary"
                    block
                    disabled={busy}
                    onClick={() => submit(props.actions.cancel)}
                >
                    {t('auth.start_again')}
                </Button>
            </AuthFrame>
        </>
    );
}
