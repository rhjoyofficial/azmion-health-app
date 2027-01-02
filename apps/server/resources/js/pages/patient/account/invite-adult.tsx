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
    wrapButton,
} from '@/kit/accounts/account-page';
import {
    IssuedCode,
    NumberConfirmDialog,
    WaitingInvitation,
} from '@/kit/accounts/invitation-parts';
import { LimitLine } from '@/kit/accounts/limit-line';
import { namesOf } from '@/kit/accounts/seen-by';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import type { FieldErrors } from '@/kit/auth/code-step';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { Select } from '@/kit/forms/select';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    InviteAdultPageProps,
    Relationship,
    SentInvitationRow,
} from '@/types/accounts-pages';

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

const emptyPhone: FieldResult<string> = { value: null, text: '' };

export default function InviteAdult(props: InviteAdultPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { busy, send } = useBusy(run);
    const [phone, setPhone] = useState<FieldResult<string>>(emptyPhone);
    const [relationship, setRelationship] = useState('');
    // The names the tick was put on: other names take it off again.
    const grown = props.grownDependants;
    const shown = grown.map((one) => one.id).join();
    const [agreedTo, setAgreedTo] = useState<string | null>(null);
    const agreed = agreedTo === shown;
    // What this page found missing on the last try, before anything is asked or sent.
    const [checks, setChecks] = useState<FieldErrors>({});
    // A new key empties the number box after the invitation went out.
    const [formKey, setFormKey] = useState(0);
    const [confirming, setConfirming] = useState(false);
    const [cancelling, setCancelling] = useState<SentInvitationRow | null>(
        null,
    );
    const [cancelOpen, setCancelOpen] = useState(false);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        const found: FieldErrors = {};

        if (phone.value === null) {
            found.phone = phone.error ?? t('auth_errors.phone_invalid');
        }

        if (relationship === '') {
            found.relationship = t('forms.required');
        }

        if (grown.length > 0 && !agreed) {
            found.agreed = t('accounts.invite.agreed_needed');
        }

        setChecks(found);

        if (Object.keys(found).length === 0) {
            setConfirming(true);
        }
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
                    relationship,
                    ...(grown.length === 0
                        ? {}
                        : {
                              agreed,
                              dependants: grown.map((one) => one.id),
                          }),
                },
            },
            {
                onSuccess: () => {
                    setConfirming(false);
                    setPhone(emptyPhone);
                    setRelationship('');
                    setAgreedTo(null);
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
            failedWrite="create"
            back={{
                href: props.actions.back,
                label: t('accounts.invite.back'),
            }}
            problem={props.problem}
            dialog={dialog}
        >
            <IssuedCode code={props.issuedCode} />
            <AccountCard title={t('accounts.invite.form_title')}>
                <p className="text-body text-text-secondary">
                    {props.group
                        ? t('accounts.invite.joins', {
                              group: props.group.name,
                          })
                        : t('accounts.invite.first_group')}
                </p>
                <form
                    key={formKey}
                    noValidate
                    onSubmit={submit}
                    className="flex flex-col gap-4"
                >
                    <FormField
                        label={t('accounts.invite.phone')}
                        hint={t('accounts.invite.phone_hint')}
                        error={checks.phone ?? errors.phone}
                        required
                    >
                        {(control) => (
                            <PhoneInput
                                {...control}
                                onValueChange={(result) => {
                                    setPhone(result);
                                    setChecks((all) => ({
                                        ...all,
                                        phone: undefined,
                                    }));
                                }}
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('accounts.invite.relationship')}
                        error={checks.relationship ?? errors.relationship}
                        required
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={relationship}
                                onChange={(event) => {
                                    setRelationship(event.target.value);
                                    setChecks((all) => ({
                                        ...all,
                                        relationship: undefined,
                                    }));
                                }}
                                options={relationships.map((value) => ({
                                    value,
                                    label: t(`accounts.relationship.${value}`),
                                }))}
                            />
                        )}
                    </FormField>
                    <p className="text-body text-text-primary">
                        {t('accounts.invite.what_they_can')}
                    </p>
                    {grown.length === 0 ? null : (
                        <>
                            <p className="text-body wrap-anywhere text-text-primary">
                                {t('accounts.invite.grown', {
                                    names: namesOf(grown),
                                })}
                            </p>
                            <Checkbox
                                id="agreed"
                                label={t('accounts.invite.agreed', {
                                    names: namesOf(grown),
                                })}
                                required
                                checked={agreed}
                                onCheckedChange={(state) => {
                                    setAgreedTo(state === true ? shown : null);
                                    setChecks((all) => ({
                                        ...all,
                                        agreed: undefined,
                                    }));
                                }}
                                error={checks.agreed ?? errors.agreed}
                            />
                        </>
                    )}
                    <Button
                        type="submit"
                        className={`${wrapButton} self-start`}
                    >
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
                            <WaitingInvitation
                                key={invitation.invitationId}
                                invitation={invitation}
                                onCancel={() => {
                                    setCancelling(invitation);
                                    setCancelOpen(true);
                                }}
                            />
                        ))}
                    </ul>
                )}
            </AccountCard>
            <NumberConfirmDialog
                open={confirming}
                onOpenChange={setConfirming}
                phone={phone.value}
                description={t('accounts.invite.confirm_body')}
                confirmLabel={t('accounts.invite.send')}
                busy={busy}
                onConfirm={sendInvitation}
            >
                <LimitLine sending={busy} />
            </NumberConfirmDialog>
            {cancelling ? (
                <ConfirmDialog
                    open={cancelOpen}
                    onOpenChange={setCancelOpen}
                    tone="danger"
                    title={t('accounts.family.cancel_invitation_title', {
                        phone: cancelling.phoneMasked,
                    })}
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
                >
                    <LimitLine sending={busy} />
                </ConfirmDialog>
            ) : null}
        </AccountPage>
    );
}
