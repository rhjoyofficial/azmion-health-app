// The public start of the doctor sign-up (plan-WP-11 decision 5): the number, then the code sent to
// it. The words after the send are the same for every number, so the page never says who has an
// account. Closed in the settings, it says so and shows no form.
import { Head, Link } from '@inertiajs/react';
import { useId, useState } from 'react';
import {
    AuthFrame,
    CodeStep,
    DevMessagesHint,
    PhoneStep,
    ProblemAlert,
    problemText,
    useAuthSubmit,
    usePageErrors,
} from '@/kit/auth/code-step';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import type { SignUpStartPageProps } from '@/types/doctors-pages';

export default function SignUpStart(props: SignUpStartPageProps) {
    const { t, locale } = useI18n();
    const errors = usePageErrors();
    const { busy, submit } = useAuthSubmit();
    const papersId = useId();
    const [otherNumber, setOtherNumber] = useState(false);
    const { sendCode, verifyCode, signIn } = props.actions;
    const atCode = props.step === 'code' && !otherNumber;
    const codeProblem =
        atCode && props.problem?.code === 'code_invalid'
            ? problemText(t, props.problem)
            : undefined;

    return (
        <>
            <Head title={t('doctors.signup.title')} />
            <AuthFrame
                surface="console"
                title={t('doctors.signup.title')}
                description={
                    props.isOpen && !atCode
                        ? t('doctors.signup.intro')
                        : undefined
                }
            >
                {props.isOpen ? null : (
                    <Alert tone="info" title={t('doctors.signup.closed_title')}>
                        {t('doctors.signup.closed_text')}
                    </Alert>
                )}
                {otherNumber ? null : (
                    <ProblemAlert
                        problem={props.problem}
                        surface="console"
                        className={codeProblem ? 'sr-only' : undefined}
                    />
                )}
                {atCode ? (
                    <p
                        role="status"
                        aria-live="polite"
                        className="text-body text-text-secondary"
                    >
                        {t('doctors.signup.code_sent')}:{' '}
                        <span
                            dir="ltr"
                            className="text-body-strong text-text-primary"
                        >
                            {props.phoneMasked}
                        </span>
                    </p>
                ) : null}
                {sendCode && !atCode ? (
                    <>
                        {props.documentsNeeded.length > 0 ? (
                            <div className="flex flex-col gap-2">
                                <h2
                                    id={papersId}
                                    className="text-label text-text-primary"
                                >
                                    {t('doctors.signup.documents')}
                                </h2>
                                <ul
                                    aria-labelledby={papersId}
                                    className="flex list-disc flex-col gap-1 pl-5 text-body text-text-secondary"
                                >
                                    {props.documentsNeeded.map((paper) => (
                                        <li key={paper.en}>{paper[locale]}</li>
                                    ))}
                                </ul>
                            </div>
                        ) : null}
                        <PhoneStep
                            error={errors.phone}
                            busy={busy}
                            onSubmit={(phone) => submit(sendCode, { phone })}
                        />
                    </>
                ) : null}
                {sendCode && verifyCode && atCode ? (
                    <>
                        <CodeStep
                            codeLength={props.codeLength}
                            resendAfterSeconds={props.resendAfterSeconds}
                            manyAsk={props.manyAskForCodes}
                            error={errors.code ?? codeProblem}
                            busy={busy}
                            onVerify={(code) => submit(verifyCode, { code })}
                            onResend={() => submit(sendCode, { resend: true })}
                            onChangeNumber={() => setOtherNumber(true)}
                        />
                        <DevMessagesHint url={props.devMessagesUrl} />
                    </>
                ) : null}
                <Link
                    href={signIn}
                    className="self-start text-body-strong text-text-link underline"
                >
                    {t('doctors.signup.sign_in')}
                </Link>
            </AuthFrame>
        </>
    );
}
