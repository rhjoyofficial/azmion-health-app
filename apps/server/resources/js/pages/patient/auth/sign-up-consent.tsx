// WB-15 sign-up consent (plan-WP-07 decision 36, FR-ACC-06): the two ticks after the code. Tick 1
// (terms, privacy, recording and AI listening) is required; tick 2 (improvement and offers) is
// optional. Each tick is sent with the version of the document the person read.
import { Head } from '@inertiajs/react';
import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import {
    AuthFrame,
    ProblemAlert,
    useAuthSubmit,
    usePageErrors,
} from '@/kit/auth/code-step';
import type { FieldErrors } from '@/kit/auth/code-step';
import { DraftMark } from '@/kit/display/draft-mark';
import { Checkbox } from '@/kit/forms/checkbox';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { Stepper } from '@/kit/forms/stepper';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    ConsentDocument,
    SignUpConsentPageProps,
} from '@/types/auth-pages';

/** One consent document: title, draft mark, the text in a scrollable box, and its tick. */
export function ConsentDocumentBlock({
    document,
    checked,
    onCheckedChange,
    error,
    children,
}: {
    document: ConsentDocument;
    checked: boolean;
    onCheckedChange: (checked: boolean) => void;
    error?: string;
    children?: ReactNode;
}) {
    const { t } = useI18n();
    const titleId = useId();

    return (
        <section
            aria-labelledby={titleId}
            className="flex flex-col gap-3 rounded-md border border-border-default p-4"
        >
            <div className="flex flex-wrap items-center gap-2">
                <h2 id={titleId} className="text-h2 text-text-primary">
                    {document.title}
                </h2>
                {document.isDraft ? <DraftMark /> : null}
            </div>
            {children}
            <div
                role="region"
                aria-label={t('auth.consent.text_of', {
                    title: document.title,
                })}
                // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- the text box scrolls; the keyboard must reach it to read the terms (WCAG 2.1.1)
                tabIndex={0}
                className="flex max-h-48 flex-col gap-2 overflow-y-auto rounded-sm bg-surface-sunken p-3 text-body text-text-secondary"
            >
                {document.body.map((paragraph, index) => (
                    <p key={index}>{paragraph}</p>
                ))}
            </div>
            <Checkbox
                id={document.key}
                label={
                    document.required
                        ? t('auth.agree_required')
                        : t('auth.agree_optional')
                }
                required={document.required}
                checked={checked}
                onCheckedChange={(state) => onCheckedChange(state === true)}
                error={error}
            />
        </section>
    );
}

/**
 * The tick payload: { ticks: { key: boolean }, versions: { key: number }, shownLocale }. The language is the one of
 * the texts on the page, never the one of the interface: the consent names the words the person read.
 */
export function consentPayload(
    documents: ConsentDocument[],
    ticks: Record<string, boolean>,
) {
    return {
        ticks: Object.fromEntries(
            documents.map((document) => [
                document.key,
                ticks[document.key] === true,
            ]),
        ),
        versions: Object.fromEntries(
            documents.map((document) => [document.key, document.version]),
        ),
        shownLocale: documents[0]?.locale,
    };
}

export default function SignUpConsent(props: SignUpConsentPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, submit, submits } = useAuthSubmit();
    const [ticks, setTicks] = useState<Record<string, boolean>>({});
    const [clientErrors, setClientErrors] = useState<FieldErrors>({});
    const shown = { ...errors, ...clientErrors };

    return (
        <>
            <Head title={t('auth.create_account')} />
            <AuthFrame
                surface="patient_web"
                title={t('auth.create_account')}
                description={
                    <>
                        {t('auth.signup.for_number')}{' '}
                        <span
                            dir="ltr"
                            className="text-body-strong text-text-primary"
                        >
                            {props.phoneMasked}
                        </span>
                    </>
                }
            >
                <Stepper
                    label={t('auth.create_account')}
                    steps={[
                        t('auth.signup.step_phone'),
                        t('auth.signup.step_terms'),
                        t('auth.signup.step_details'),
                    ]}
                    current={2}
                />
                <ProblemAlert problem={props.problem} surface="patient_web" />
                <ErrorSummary errors={shown} focusKey={submits} />
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const missing: FieldErrors = Object.fromEntries(
                            props.documents
                                .filter(
                                    (document) =>
                                        document.required &&
                                        ticks[document.key] !== true,
                                )
                                .map((document) => [
                                    document.key,
                                    t('auth_errors.consent_required'),
                                ]),
                        );
                        setClientErrors(missing);

                        if (Object.keys(missing).length === 0) {
                            submit(
                                props.actions.submit,
                                consentPayload(props.documents, ticks),
                            );
                        }
                    }}
                >
                    {props.documents.map((document) => (
                        <ConsentDocumentBlock
                            key={document.key}
                            document={document}
                            checked={ticks[document.key] === true}
                            onCheckedChange={(checked) => {
                                setTicks((all) => ({
                                    ...all,
                                    [document.key]: checked,
                                }));
                                setClientErrors((all) => ({
                                    ...all,
                                    [document.key]: undefined,
                                }));
                            }}
                            error={shown[document.key]}
                        />
                    ))}
                    <Button type="submit" block loading={busy}>
                        {t('auth.continue')}
                    </Button>
                </form>
                <Button
                    variant="secondary"
                    block
                    disabled={busy}
                    onClick={() => submit(props.actions.cancel)}
                >
                    {t('common.actions.cancel')}
                </Button>
            </AuthFrame>
        </>
    );
}
