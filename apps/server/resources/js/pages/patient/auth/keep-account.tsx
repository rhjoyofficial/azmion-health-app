// "Keep your account?" (plan-WP-08 decision 51, CR-28): where a sign-in to a switched-off account
// stops, after code and PIN. The page says three things in this order: what is switched off now,
// until which day the person can still change their mind, and what is gone for good after it. The
// day comes from the server, and so does the word that it has passed: the browser compares nothing.
// Signing in or closing the page changes nothing. "Keep my account" is the biggest button; the
// other choice changes no date and only ends this sign-in, so it needs no confirm. When the
// required consent is not current its text stands here with its tick, and "Keep" needs the tick.
import { Head } from '@inertiajs/react';
import { CalendarClock, PowerOff, Trash2 } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import {
    ConsentTextBlock,
    consentTextPayload,
    useConsentTicks,
} from '@/kit/accounts/consent-text';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import {
    AuthFrame,
    ProblemAlert,
    useAuthSubmit,
    usePageErrors,
} from '@/kit/auth/code-step';
import { Alert } from '@/kit/feedback/alert';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { Translate } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { KeepAccountPageProps } from '@/types/accounts-pages';

/** One of the three things to understand: a heading that says it, and a line or two under it. */
function Part({
    icon,
    title,
    children,
}: {
    icon: LucideIcon;
    title: string;
    children: ReactNode;
}) {
    const titleId = useId();

    return (
        <section aria-labelledby={titleId} className="flex min-w-0 gap-3">
            <Icon icon={icon} className="mt-0.5 shrink-0 text-icon-default" />
            <div className="flex min-w-0 flex-col gap-1">
                <h2 id={titleId} className="text-body-strong text-text-primary">
                    {title}
                </h2>
                {children}
            </div>
        </section>
    );
}

/** The words of a refusal of Accounts; null for a code that is not in accounts_errors. */
function refusalWords(t: Translate, code: string): string | null {
    const key = `accounts_errors.${code}`;
    const words = t(key);

    return words === key ? null : words;
}

export default function KeepAccount(props: KeepAccountPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const errors = usePageErrors();
    const { busy, submit, submits } = useAuthSubmit();
    const texts = props.consent === null ? [] : [props.consent];
    // The tick belongs to the version of the text shown (useConsentTicks says why).
    const { ticks, setTick } = useConsentTicks(texts);
    const [choice, setChoice] = useState<'keep' | 'delete' | null>(null);
    /** "Keep" was pressed without the tick, so many times. */
    const [missed, setMissed] = useState(0);
    const noteId = useId();
    const date = format.date(props.eraseAfter);
    const { consent, datePassed, problem } = props;
    const ticked = consent === null || ticks[consent.key] === true;
    // A refusal of Accounts has its words in accounts_errors, one of the sign-in in auth_errors.
    const refusal = problem === null ? null : refusalWords(t, problem.code);
    const shownErrors: Record<string, string | undefined> =
        consent !== null && missed > 0 && !ticked
            ? {
                  ...errors,
                  [consent.key]: t('accounts_errors.keep_needs_consent'),
              }
            : errors;

    const send = (next: 'keep' | 'delete') => {
        setChoice(next);
        submit(props.actions.submit, {
            choice: next,
            // Whoever leaves gives no consent on the way out.
            ...(next === 'keep' && consent !== null
                ? {
                      ...consentTextPayload(texts, ticks),
                      shownLocale: consent.locale,
                  }
                : {}),
        });
    };

    return (
        <>
            <Head title={t('accounts.keep.title')} />
            <AuthFrame
                surface="patient_web"
                title={t('accounts.keep.title')}
                description={t(
                    datePassed ? 'accounts.keep.passed' : 'accounts.keep.off',
                    { date },
                )}
            >
                {refusal !== null ? (
                    <Alert tone="danger" announce title={refusal} />
                ) : (
                    <ProblemAlert problem={problem} surface="patient_web" />
                )}
                <ErrorSummary
                    errors={shownErrors}
                    fieldIds={
                        consent === null
                            ? {}
                            : { [consent.key]: `consent-${consent.key}` }
                    }
                    focusKey={submits + missed}
                />
                <Part icon={PowerOff} title={t('accounts.keep.now_title')}>
                    <p className="text-body text-text-secondary">
                        {t('accounts.keep.now_body')}
                    </p>
                </Part>
                <Part
                    icon={CalendarClock}
                    title={
                        datePassed
                            ? t('accounts.keep.until_title_passed')
                            : t('accounts.keep.until_title', { date })
                    }
                >
                    <p className="text-body text-text-secondary">
                        {t('accounts.keep.until_body')}
                    </p>
                </Part>
                <Part
                    icon={Trash2}
                    title={
                        datePassed
                            ? t('accounts.keep.after_title_passed')
                            : t('accounts.keep.after_title', { date })
                    }
                >
                    <p className="text-body text-text-secondary">
                        {t(
                            datePassed
                                ? 'accounts.keep.after_body_passed'
                                : 'accounts.keep.after_body',
                        )}
                    </p>
                    <p className="text-small text-text-secondary">
                        {t('accounts.keep.kept_by_law')}
                    </p>
                </Part>
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (busy) {
                            return;
                        }

                        if (!ticked) {
                            setMissed((count) => count + 1);

                            return;
                        }

                        send('keep');
                    }}
                >
                    {consent === null ? null : (
                        <>
                            <p className="text-body-strong text-text-primary">
                                {t('accounts.keep.consent_intro')}
                            </p>
                            <ConsentTextBlock
                                text={consent}
                                checked={ticks[consent.key] === true}
                                onCheckedChange={(checked) =>
                                    setTick(consent, checked)
                                }
                                error={shownErrors[consent.key]}
                            />
                        </>
                    )}
                    <LimitLine sending={busy} />
                    <Button
                        type="submit"
                        block
                        className="h-14 text-h2"
                        loading={busy && choice === 'keep'}
                        disabled={busy && choice === 'delete'}
                    >
                        {t('accounts.keep.keep')}
                    </Button>
                </form>
                <div className="flex flex-col gap-2">
                    <Button
                        variant="secondary"
                        block
                        aria-describedby={datePassed ? undefined : noteId}
                        loading={busy && choice === 'delete'}
                        disabled={busy && choice === 'keep'}
                        onClick={() => send('delete')}
                    >
                        {t(
                            datePassed
                                ? 'accounts.keep.delete_passed'
                                : 'accounts.keep.delete',
                        )}
                    </Button>
                    {datePassed ? null : (
                        <p
                            id={noteId}
                            className="text-small text-text-secondary"
                        >
                            {t('accounts.keep.delete_note')}
                        </p>
                    )}
                </div>
            </AuthFrame>
        </>
    );
}
