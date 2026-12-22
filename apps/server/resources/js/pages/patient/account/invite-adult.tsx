// PA-88 Invite a family adult (plan-WP-08 decision 14): the number is typed, shown once as it was
// typed ("Is this the right number?") and only the confirmed request is sent, with the second step
// where the server asks for it (decision 46: the accepted adult manages every dependant). The page
// the send comes back to prints the 6-digit code once (IssuedCode); the waiting list shows masked
// numbers only. Nothing of the code or the number is kept after the send.
import { useState } from 'react';
import type { FormEvent } from 'react';
import {
    AccountCard,
    AccountPage,
    useAccountRun,
    useBusy,
} from '@/kit/accounts/account-page';
import {
    IssuedCode,
    NumberConfirmDialog,
} from '@/kit/accounts/invitation-parts';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import { Badge } from '@/kit/display/badge';
import { DateText } from '@/kit/display/text';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { formatPhoneNational } from '@/kit/forms/parse';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { Select } from '@/kit/forms/select';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    InviteAdultPageProps,
    Relationship,
    SentInvitationRow,
} from '@/types/accounts-pages';

/** A button whose words may wrap: a long Bangla label must not push a 360 px screen wide. */
const wrap = 'h-auto max-w-full py-2 text-center whitespace-normal';

/** Who an invited adult can be to the viewer (decision 13's list; a child is added, not invited). */
const relationships: Relationship[] = [
    'spouse',
    'father',
    'mother',
    'sibling',
    'son',
    'daughter',
    'grandparent',
    'grandchild',
    'other',
];

/** "+880 1712-345678": the number as the form shows it, for the one confirm. */
function shownNumber(e164: string): string {
    return `+880 ${formatPhoneNational(e164.replace(/^\+880/, ''))}`;
}

const emptyPhone: FieldResult<string> = { value: null, text: '' };

export default function InviteAdult(props: InviteAdultPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { busy, send } = useBusy(run);
    const [phone, setPhone] = useState<FieldResult<string>>(emptyPhone);
    const [relationship, setRelationship] = useState('');
    const [phoneError, setPhoneError] = useState<string>();
    // A new key empties the number box after the invitation went out.
    const [formKey, setFormKey] = useState(0);
    const [confirming, setConfirming] = useState(false);
    const [cancelling, setCancelling] = useState<SentInvitationRow | null>(
        null,
    );
    const [cancelOpen, setCancelOpen] = useState(false);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (phone.value === null) {
            setPhoneError(phone.error ?? t('auth_errors.phone_invalid'));

            return;
        }

        setPhoneError(undefined);
        setConfirming(true);
    };

    const sendInvitation = () => {
        if (phone.value === null) {
            return;
        }

        send(
            {
                method: 'post',
                url: props.actions.submit,
                data: {
                    phone: phone.value,
                    confirmed: true,
                    relationship: relationship === '' ? null : relationship,
                },
            },
            {
                onSuccess: () => {
                    setConfirming(false);
                    setPhone(emptyPhone);
                    setRelationship('');
                    setFormKey((key) => key + 1);
                },
                onError: () => setConfirming(false),
                onDeferred: () => setConfirming(false),
            },
        );
    };

    return (
        <AccountPage
            title={t('accounts.invite.title')}
            back={{
                href: props.actions.back,
                label: t('accounts.invite.back'),
            }}
            problem={props.problem}
            dialog={dialog}
        >
            <IssuedCode code={props.issuedCode} />
            <AccountCard title={t('accounts.invite.form_title')}>
                <div className="flex flex-col gap-1 text-body text-text-secondary">
                    <p>
                        {props.group
                            ? t('accounts.invite.joins', {
                                  group: props.group.name,
                              })
                            : t('accounts.invite.first_group')}
                    </p>
                    <p>{t('accounts.invite.what_they_can')}</p>
                </div>
                <form
                    key={formKey}
                    noValidate
                    onSubmit={submit}
                    className="flex flex-col gap-4"
                >
                    <FormField
                        label={t('accounts.invite.phone')}
                        hint={t('accounts.invite.phone_hint')}
                        error={phoneError ?? errors.phone}
                        required
                    >
                        {(control) => (
                            <PhoneInput
                                {...control}
                                onValueChange={(result) => {
                                    setPhone(result);
                                    setPhoneError(undefined);
                                }}
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('accounts.invite.relationship')}
                        error={errors.relationship}
                        optional
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={relationship}
                                onChange={(event) =>
                                    setRelationship(event.target.value)
                                }
                                options={relationships.map((value) => ({
                                    value,
                                    label: t(`accounts.relationship.${value}`),
                                }))}
                            />
                        )}
                    </FormField>
                    <Button type="submit" className={`${wrap} self-start`}>
                        {t('accounts.invite.continue')}
                    </Button>
                </form>
            </AccountCard>
            <AccountCard title={t('accounts.invite.pending_title')}>
                {props.pending.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('accounts.invite.pending_none')}
                    </p>
                ) : (
                    <ul className="flex flex-col divide-y divide-border-default">
                        {props.pending.map((invitation) => (
                            <li
                                key={invitation.invitationId}
                                className="flex flex-wrap items-center gap-3 py-3"
                            >
                                <div className="flex min-w-0 flex-1 basis-40 flex-col gap-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span
                                            dir="ltr"
                                            className="text-body-strong text-text-primary"
                                        >
                                            {invitation.phoneMasked}
                                        </span>
                                        <Badge tone="warning">
                                            {t('accounts.family.waiting')}
                                        </Badge>
                                    </div>
                                    {invitation.relationship ? (
                                        <span className="text-small text-text-secondary">
                                            {t(
                                                `accounts.relationship.${invitation.relationship}`,
                                            )}
                                        </span>
                                    ) : null}
                                    <p className="text-small text-text-secondary">
                                        {t('accounts.family.valid_until')}{' '}
                                        <DateText
                                            value={invitation.expiresAt}
                                        />
                                    </p>
                                </div>
                                <Button
                                    variant="secondary"
                                    className={wrap}
                                    onClick={() => {
                                        setCancelling(invitation);
                                        setCancelOpen(true);
                                    }}
                                >
                                    <span>
                                        {t('accounts.family.cancel_invitation')}
                                        <span className="sr-only">
                                            {t('accounts.family.for_name', {
                                                name: invitation.phoneMasked,
                                            })}
                                        </span>
                                    </span>
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </AccountCard>
            <NumberConfirmDialog
                open={confirming}
                onOpenChange={setConfirming}
                phone={phone.value === null ? '' : shownNumber(phone.value)}
                description={t('accounts.invite.confirm_body')}
                confirmLabel={t('accounts.invite.send')}
                busy={busy}
                onConfirm={sendInvitation}
            />
            {cancelling ? (
                <ConfirmDialog
                    open={cancelOpen}
                    onOpenChange={setCancelOpen}
                    tone="danger"
                    title={t('accounts.family.cancel_invitation_title')}
                    description={t('accounts.family.cancel_invitation_body')}
                    confirmLabel={t('accounts.family.cancel_invitation')}
                    cancelLabel={t('accounts.family.keep')}
                    busy={busy}
                    onConfirm={() =>
                        send(
                            {
                                method: 'delete',
                                url: cancelling.cancelUrl,
                            },
                            {
                                onSuccess: () => setCancelOpen(false),
                                onError: () => setCancelOpen(false),
                                onDeferred: () => setCancelOpen(false),
                            },
                        )
                    }
                />
            ) : null}
        </AccountPage>
    );
}
