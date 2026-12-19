// Authenticator pieces for staff and doctors (plan-WP-07 decisions 13, 14, R20):
// - TotpEnrolmentPanel: the QR (a server-made data URI in an <img>, never injected markup), the
//   secret as text for typing by hand, and the 6-digit code that confirms the app works.
// - RecoveryCodes: the 8 one-time codes, shown once after enrolment or regeneration. The page
//   that carries them is history-encrypted and no-store (R20); nothing here stores them.
import { Check, Copy, KeyRound } from 'lucide-react';
import { useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { OtpInput } from '@/kit/forms/otp-input';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { TotpEnrolmentProps } from '@/types/auth-pages';
import { CODE_LENGTH } from './code-step';

/** Copies text; the button says "Copied" for a moment (and a live region tells screen readers). */
function CopyButton({ text, label }: { text: string; label: string }) {
    const { t } = useI18n();
    const [copied, setCopied] = useState(false);

    return (
        <>
            <Button
                variant="secondary"
                size="sm"
                icon={copied ? Check : Copy}
                onClick={() => {
                    void navigator.clipboard?.writeText(text).then(() => {
                        setCopied(true);
                        setTimeout(() => setCopied(false), 2000);
                    });
                }}
            >
                {copied ? t('auth.copied') : label}
            </Button>
            <span role="status" className="sr-only">
                {copied ? t('auth.copied') : ''}
            </span>
        </>
    );
}

export function RecoveryCodes({ codes }: { codes: string[] }) {
    const { t } = useI18n();
    const headingId = useId();

    return (
        <section
            aria-labelledby={headingId}
            className="flex flex-col gap-4 rounded-lg border border-border-warning bg-surface-card p-6 max-sm:p-4"
        >
            <h2 id={headingId} className="text-h2 text-text-primary">
                {t('auth.recovery.title')}
            </h2>
            <Alert tone="warning" title={t('auth.recovery.once_title')}>
                {t('auth.recovery.once_body')}
            </Alert>
            <ol
                aria-label={t('auth.recovery.list_label')}
                className="grid grid-cols-2 gap-2 max-sm:grid-cols-1"
            >
                {codes.map((code) => (
                    <li
                        key={code}
                        dir="ltr"
                        className="rounded-md bg-surface-sunken px-3 py-2 text-center text-mono text-text-primary"
                    >
                        {code}
                    </li>
                ))}
            </ol>
            <div className="flex flex-wrap gap-2">
                <CopyButton
                    text={codes.join('\n')}
                    label={t('auth.recovery.copy')}
                />
            </div>
        </section>
    );
}

export function TotpEnrolmentPanel({
    totp,
    error,
    busy = false,
    headingLevel = 3,
    onConfirm,
}: {
    totp: TotpEnrolmentProps;
    error?: string;
    busy?: boolean;
    /** 3 inside a security card (under its h2); 2 when the panel sits right under the page h1. */
    headingLevel?: 2 | 3;
    onConfirm: (code: string) => void;
}) {
    const { t } = useI18n();
    const headingId = useId();
    const Heading = headingLevel === 2 ? 'h2' : 'h3';
    const [code, setCode] = useState('');
    const [clientError, setClientError] = useState<string>();

    const confirm = (value: string) => {
        if (value.length !== CODE_LENGTH) {
            setClientError(t('auth.code_format'));

            return;
        }

        setClientError(undefined);
        onConfirm(value);
    };

    return (
        <section aria-labelledby={headingId} className="flex flex-col gap-4">
            <Heading
                id={headingId}
                className="flex items-center gap-2 text-body-strong text-text-primary"
            >
                <Icon icon={KeyRound} tone="primary" />
                {t('auth.totp.title')}
            </Heading>
            <ol className="flex list-decimal flex-col gap-1 pl-6 text-body text-text-secondary">
                <li>{t('auth.totp.step_install')}</li>
                <li>{t('auth.totp.step_scan')}</li>
                <li>{t('auth.totp.step_code')}</li>
            </ol>
            <div className="flex flex-wrap items-start gap-4">
                {/* A fixed light background in both themes, so the QR stays scannable in Night. */}
                <img
                    src={totp.qrDataUri}
                    alt={t('auth.totp.qr_alt', {
                        issuer: totp.issuer,
                        account: totp.accountLabel,
                    })}
                    width={192}
                    height={192}
                    className="size-48 rounded-md bg-surface-control-thumb p-2"
                />
                {/* At least 14rem: on a phone the key and its copy button wrap under the QR. */}
                <div className="flex min-w-56 flex-1 flex-col gap-2">
                    <p className="text-label text-text-primary">
                        {t('auth.totp.secret_label')}
                    </p>
                    <p
                        dir="ltr"
                        className="rounded-md bg-surface-sunken px-3 py-2 text-mono break-all text-text-primary"
                    >
                        {totp.secretText}
                    </p>
                    <p className="text-caption-regular text-text-secondary">
                        {t('auth.totp.account', {
                            issuer: totp.issuer,
                            account: totp.accountLabel,
                        })}
                    </p>
                    <div>
                        <CopyButton
                            text={totp.secretText.replace(/\s+/g, '')}
                            label={t('auth.totp.copy_secret')}
                        />
                    </div>
                </div>
            </div>
            <form
                noValidate
                className="flex flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    confirm(code);
                }}
            >
                <FormField
                    id="totp-confirm-code"
                    label={t('auth.totp_code')}
                    error={clientError ?? error}
                    required
                >
                    {(control) => (
                        <OtpInput
                            {...control}
                            length={CODE_LENGTH}
                            value={code}
                            onChange={(value) => {
                                setCode(value);
                                setClientError(undefined);
                            }}
                        />
                    )}
                </FormField>
                <Button type="submit" loading={busy} className="self-start">
                    {t('auth.totp.confirm')}
                </Button>
            </form>
        </section>
    );
}
