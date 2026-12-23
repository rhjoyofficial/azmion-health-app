// PA-89 Accept invitation (plan-WP-08 decisions 4, 14 and 38): the invitations sent to the viewer's
// own number. Until one is accepted its card shows only the kind, never who sent it or whom it is
// about (a wrong number must learn nothing). A family or caregiver invitation is accepted with the
// 6-digit code the inviter said by voice; the texts to agree to are ticked here and sent with the
// versions shown. Declining asks first and says what happens. No second step: accepting gives the
// viewer duties, it hands nothing of theirs out.
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import {
    AccountCard,
    AccountPage,
    useBusy,
    usePlainRun,
    wrapButton,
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
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { OtpInput } from '@/kit/forms/otp-input';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    InvitationsPageProps,
    ReceivedInvitationRow,
} from '@/types/accounts-pages';

function InvitationCard({
    invitation,
    errors,
    busy,
    send,
    onSent,
}: {
    invitation: ReceivedInvitationRow;
    /** The server's refusals, only when this card sent the last request. */
    errors: FieldErrors;
    /** A request of this page is on its way (of this card or another). */
    busy: boolean;
    send: RunAction;
    onSent: () => void;
}) {
    const { t } = useI18n();
    const [code, setCode] = useState('');
    // Client checks, shown until the next try; `sent` = this card's own request is on its way.
    const [checks, setChecks] = useState<FieldErrors>({});
    const [sent, setSent] = useState<'accept' | 'decline' | null>(null);
    const [declineOpen, setDeclineOpen] = useState(false);
    const { codeLength, documents } = invitation;
    // Ticks belong to the version of the text shown (useConsentTicks says why).
    const { ticks, setTick } = useConsentTicks(documents);

    const accept = (event: FormEvent) => {
        event.preventDefault();

        const found: FieldErrors = {};

        if (codeLength !== null && code.length !== codeLength) {
            found.code = t('accounts.invitations.code_short');
        }

        for (const text of documents) {
            if (text.required && ticks[text.key] !== true) {
                found[text.key] = t('accounts.invitations.tick_required');
            }
        }

        setChecks(found);

        if (Object.keys(found).length > 0) {
            return;
        }

        setSent('accept');
        onSent();
        send(
            {
                method: 'post',
                url: invitation.acceptUrl,
                data: {
                    code: codeLength === null ? null : code,
                    ...consentTextPayload(documents, ticks),
                    // The sign-up texts are recorded in the language they were read in.
                    ...(invitation.kind === 'own_account'
                        ? { shownLocale: documents[0]?.locale }
                        : {}),
                },
            },
            {
                // A wrong code: the boxes are emptied for the next try.
                onError: () => setCode(''),
                onFinish: () => setSent(null),
            },
        );
    };

    const decline = () => {
        setSent('decline');
        onSent();
        send(
            { method: 'post', url: invitation.declineUrl },
            {
                onSuccess: () => setDeclineOpen(false),
                onError: () => setDeclineOpen(false),
                onFinish: () => setSent(null),
            },
        );
    };

    return (
        <AccountCard
            title={t(`accounts.invitations.kind.${invitation.kind}`)}
            description={
                <>
                    {t('accounts.invitations.valid_until')}{' '}
                    <DateText value={invitation.expiresAt} />
                </>
            }
        >
            <div className="flex flex-col gap-1 text-body text-text-secondary">
                <p>{t(`accounts.invitations.about.${invitation.kind}`)}</p>
                {codeLength !== null ? (
                    <p>{t('accounts.invitations.who_later')}</p>
                ) : null}
            </div>
            {invitation.acceptFrom ? (
                <Alert
                    tone="info"
                    title={t('accounts.invitations.accept_from_why')}
                >
                    <p>
                        {t('accounts.invitations.accept_from')}{' '}
                        <DateText value={invitation.acceptFrom} />
                    </p>
                </Alert>
            ) : null}
            {invitation.turnsOnTwoStep ? (
                <Alert tone="info" title={t('accounts.invitations.two_step')} />
            ) : null}
            <form noValidate onSubmit={accept} className="flex flex-col gap-4">
                {codeLength !== null ? (
                    <FormField
                        label={t('accounts.invitations.code')}
                        hint={t('accounts.invitations.code_hint')}
                        error={checks.code ?? errors.code}
                        required
                    >
                        {(control) => (
                            <OtpInput
                                {...control}
                                length={codeLength}
                                value={code}
                                onChange={(value) => {
                                    setCode(value);
                                    setChecks((all) => ({
                                        ...all,
                                        code: undefined,
                                    }));
                                }}
                            />
                        )}
                    </FormField>
                ) : null}
                {documents.map((text) => (
                    <ConsentTextBlock
                        key={text.key}
                        // Two cards may carry the same text: the tick id names the invitation too.
                        text={{
                            ...text,
                            key: `${invitation.invitationId}-${text.key}`,
                        }}
                        checked={ticks[text.key] === true}
                        onCheckedChange={(checked) => {
                            setTick(text, checked);
                            setChecks((all) => ({
                                ...all,
                                [text.key]: undefined,
                            }));
                        }}
                        error={
                            checks[text.key] ??
                            errors[text.key] ??
                            errors[`ticks.${text.key}`] ??
                            // Of the whole set: a tick is missing, or a text changed.
                            (text.required && ticks[text.key] !== true
                                ? (errors.versions ?? errors.ticks)
                                : undefined)
                        }
                    />
                ))}
                <LimitLine sending={sent === 'accept'} />
                <div className="flex flex-wrap gap-2">
                    <Button
                        type="submit"
                        className={wrapButton}
                        loading={sent === 'accept'}
                        disabled={
                            invitation.acceptFrom !== null ||
                            (busy && sent !== 'accept')
                        }
                    >
                        {t('accounts.invitations.accept')}
                    </Button>
                    <Button
                        variant="secondary"
                        className={wrapButton}
                        disabled={busy}
                        onClick={() => setDeclineOpen(true)}
                    >
                        {t('accounts.invitations.decline')}
                    </Button>
                </div>
            </form>
            <ConfirmDialog
                open={declineOpen}
                onOpenChange={setDeclineOpen}
                tone="danger"
                title={t('accounts.invitations.decline_title')}
                description={t('accounts.invitations.decline_body')}
                confirmLabel={t('accounts.invitations.decline')}
                cancelLabel={t('accounts.invitations.keep')}
                busy={sent === 'decline'}
                onConfirm={decline}
            >
                <LimitLine sending={sent === 'decline'} />
            </ConfirmDialog>
        </AccountCard>
    );
}

const noErrors: FieldErrors = {};

export default function Invitations(props: InvitationsPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, send } = useBusy(usePlainRun());
    // The card that sent the last request: the server's field refusals belong to it alone.
    const [lastSent, setLastSent] = useState<string | null>(null);

    return (
        <AccountPage
            title={t('accounts.invitations.title')}
            intro={t('accounts.invitations.intro')}
            back={{
                href: props.actions.back,
                label: t('accounts.invite.back'),
            }}
        >
            {props.stay ? (
                <AccountCard
                    title={t('accounts.invitations.stay_title', {
                        family: props.stay.familyName,
                    })}
                    description={
                        <>
                            {t('accounts.own_account_stay.until')}{' '}
                            <DateText value={props.stay.until} />
                        </>
                    }
                >
                    <p className="text-body text-text-secondary">
                        {t('accounts.invitations.stay_body')}
                    </p>
                    <Button
                        asChild
                        variant="secondary"
                        className={`${wrapButton} self-start`}
                    >
                        <Link href={props.stay.url}>
                            {t('accounts.invitations.stay_open')}
                        </Link>
                    </Button>
                </AccountCard>
            ) : null}
            {props.invitations.length === 0 && !props.stay ? (
                <AccountCard>
                    <StateBlock
                        kind="empty"
                        title={t('accounts.invitations.empty_title')}
                        message={t('accounts.invitations.empty_body')}
                    />
                </AccountCard>
            ) : (
                props.invitations.map((invitation) => (
                    <InvitationCard
                        key={invitation.invitationId}
                        invitation={invitation}
                        errors={
                            lastSent === invitation.invitationId
                                ? errors
                                : noErrors
                        }
                        busy={busy}
                        send={send}
                        onSent={() => setLastSent(invitation.invitationId)}
                    />
                ))
            )}
        </AccountPage>
    );
}
