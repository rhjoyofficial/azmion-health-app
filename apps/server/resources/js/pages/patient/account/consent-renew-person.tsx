// Consent for a dependant (plan-WP-08 decision 50, FR-ACC-08): the sign-up texts that are due for
// one managed person, each with what changed and its own tick. The manager gives them: the server
// writes the rows with the manager as giver and the context `reconsent`. The optional text alone
// comes here too, for a dependant or for the viewer (`own`): only the viewer's own page acts for
// nobody. The required tick is needed to save here; "Do it later" is always there, and the page
// says what waits until then.
// An unticked required box is never sent as a refusal: this page gives consent, it does not
// withdraw it (that is the consent history page, with its own confirm).
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import {
    AccountCard,
    AccountPage,
    useBusy,
    usePlainRun,
} from '@/kit/accounts/account-page';
import {
    ConsentTextBlock,
    consentTextPayload,
    useConsentTicks,
} from '@/kit/accounts/consent-text';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import type { FieldErrors } from '@/kit/auth/code-step';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { useI18n } from '@/kit/i18n/i18n';
import type { ConsentRenewPersonPageProps } from '@/types/accounts-pages';

export default function ConsentRenewPerson(props: ConsentRenewPersonPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, send } = useBusy(usePlainRun());
    // Ticks belong to the version of the text shown (useConsentTicks says why).
    const { ticks, setTick } = useConsentTicks(props.documents);
    const [clientErrors, setClientErrors] = useState<FieldErrors>({});
    const [submits, setSubmits] = useState(0);
    const name = props.person.name;
    // The optional text alone: nothing is needed and nothing waits for it.
    const optionalOnly =
        props.documents.length > 0 &&
        !props.documents.some((document) => document.required);

    // The refusal of each tick, by the key of its text.
    const shown: FieldErrors = Object.fromEntries(
        props.documents.map((document) => [
            document.key,
            clientErrors[document.key] ??
                errors[document.key] ??
                // Of the whole set: a text changed while the page was open, or a tick is missing.
                (optionalOnly ||
                (document.required && ticks[document.key] !== true)
                    ? (errors.versions ?? errors.ticks)
                    : undefined),
        ]),
    );

    return (
        <AccountPage
            title={
                optionalOnly
                    ? t('accounts.consents.agreements.optional')
                    : t('accounts.picker.consent_needed', { name })
            }
            documentTitle={t('accounts.consent_person.card')}
            personName={props.own ? null : name}
            intro={
                optionalOnly
                    ? props.own
                        ? t('accounts.consent_person.optional_intro_own')
                        : t('accounts.consent_person.optional_intro', { name })
                    : props.documents.length > 0
                      ? t('accounts.consent_person.intro', { name })
                      : undefined
            }
            back={{
                href: props.actions.back,
                label: t('accounts.consent_person.back'),
            }}
            problem={props.problem}
        >
            {props.documents.length === 0 ? (
                <AccountCard>
                    <StateBlock
                        kind="empty"
                        title={t('accounts.consent_person.none', { name })}
                        message=""
                    />
                </AccountCard>
            ) : (
                <AccountCard title={t('accounts.consent_person.card')}>
                    {optionalOnly ? null : (
                        <Alert
                            tone="warning"
                            title={t('accounts.consent_person.until', { name })}
                        />
                    )}
                    {props.aiListeningOff ? (
                        <p className="text-body-strong text-text-primary">
                            {t('accounts.consent_person.ai_off')}
                        </p>
                    ) : null}
                    <ErrorSummary
                        errors={shown}
                        fieldIds={Object.fromEntries(
                            props.documents.map((document) => [
                                document.key,
                                `consent-${document.key}`,
                            ]),
                        )}
                        focusKey={submits}
                    />
                    <form
                        noValidate
                        className="flex flex-col gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();

                            if (busy) {
                                return;
                            }

                            const missing: FieldErrors = Object.fromEntries(
                                props.documents
                                    .filter(
                                        (document) =>
                                            document.required &&
                                            ticks[document.key] !== true,
                                    )
                                    .map((document) => [
                                        document.key,
                                        t(
                                            'accounts.consent_person.required_missing',
                                            { name },
                                        ),
                                    ]),
                            );

                            setClientErrors(missing);
                            setSubmits((count) => count + 1);

                            if (Object.keys(missing).length === 0) {
                                send({
                                    method: 'post',
                                    url: props.actions.submit,
                                    data: {
                                        ...consentTextPayload(
                                            props.documents,
                                            ticks,
                                        ),
                                        // The language the server says the texts are in, never the toggle of the page.
                                        shownLocale: props.documents[0]?.locale,
                                    },
                                });
                            }
                        }}
                    >
                        {props.documents.map((document) => (
                            <ConsentTextBlock
                                key={document.key}
                                text={document}
                                label={
                                    props.own
                                        ? undefined
                                        : document.required
                                          ? t(
                                                'accounts.consent_person.agree_required',
                                                { name },
                                            )
                                          : t(
                                                'accounts.consent_person.agree_optional',
                                                { name },
                                            )
                                }
                                checked={ticks[document.key] === true}
                                onCheckedChange={(checked) =>
                                    setTick(document, checked)
                                }
                                error={shown[document.key]}
                            >
                                {document.changes.length > 0 ? (
                                    <div className="flex flex-col gap-1">
                                        <p className="text-label text-text-primary">
                                            {t(
                                                'accounts.consent_person.what_changed',
                                            )}
                                        </p>
                                        <ul className="flex list-disc flex-col gap-1 pl-6 text-body text-text-secondary">
                                            {document.changes.map((change) => (
                                                <li key={change}>{change}</li>
                                            ))}
                                        </ul>
                                    </div>
                                ) : null}
                            </ConsentTextBlock>
                        ))}
                        <LimitLine sending={busy} />
                        <Button type="submit" block loading={busy}>
                            {t('accounts.consent_person.submit')}
                        </Button>
                        <Button asChild variant="secondary" block>
                            <Link href={props.actions.back}>
                                {t('accounts.consent_person.later')}
                            </Link>
                        </Button>
                    </form>
                </AccountCard>
            )}
        </AccountPage>
    );
}
