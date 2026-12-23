// PA-92 Move to own account (plan-WP-08 decision 38, FL-41): a dependant who reached the
// own-account age can get their own login. A managing adult types the young person's own number,
// confirms it once and starts the move; the server asks for the second step (decision 46: it hands
// a health record to another login). One move waits at a time, shown with its masked number, and
// any managing adult may cancel it. While another adult could object, the page says from which day
// it can be accepted. "Keep as is for now" only goes back.
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import {
    AccountCard,
    AccountPage,
    useAccountRun,
    useBusy,
    wrapButton,
} from '@/kit/accounts/account-page';
import { NumberConfirmDialog } from '@/kit/accounts/invitation-parts';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { useI18n } from '@/kit/i18n/i18n';
import type { OwnAccountPageProps } from '@/types/accounts-pages';

/** The offer comes back after this many days when it is left for now (decision 38: a UI constant). */
const ASK_AGAIN_DAYS = 30;

const emptyPhone: FieldResult<string> = { value: null, text: '' };

export default function OwnAccount(props: OwnAccountPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { busy, send } = useBusy(run);
    const [phone, setPhone] = useState<FieldResult<string>>(emptyPhone);
    const [phoneError, setPhoneError] = useState<string>();
    const [confirming, setConfirming] = useState(false);
    const [cancelOpen, setCancelOpen] = useState(false);
    const { name } = props.person;
    const { start } = props.actions;
    const { pending } = props;

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (phone.value === null) {
            setPhoneError(phone.error ?? t('auth_errors.phone_invalid'));

            return;
        }

        setPhoneError(undefined);
        setConfirming(true);
    };

    const close = () => setConfirming(false);

    return (
        <AccountPage
            title={t('accounts.own_account.title')}
            personName={name}
            back={{
                href: props.actions.back,
                label: t('accounts.own_account.back'),
            }}
            problem={props.problem}
            dialog={dialog}
        >
            <Alert
                tone="info"
                title={t('accounts.own_account.can_now', { name })}
            >
                <div className="flex flex-col gap-1">
                    <p>
                        {t('accounts.own_account.age', {
                            n: props.ownAccountAge,
                        })}
                    </p>
                    <p>{t('accounts.own_account.what_happens', { name })}</p>
                    {start && props.waitDays > 0 ? (
                        <p>
                            {t('accounts.own_account.wait_days', {
                                name,
                                n: props.waitDays,
                            })}
                        </p>
                    ) : null}
                </div>
            </Alert>
            {pending ? (
                <AccountCard
                    title={t('accounts.own_account.pending_title')}
                    description={t('accounts.own_account.pending_body', {
                        name,
                    })}
                >
                    <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-body">
                        <dt className="text-text-secondary">
                            {t('accounts.own_account.sent_to')}
                        </dt>
                        <dd dir="ltr" className="text-left text-text-primary">
                            {pending.phoneMasked}
                        </dd>
                        <dt className="text-text-secondary">
                            {t('accounts.own_account.started_by')}
                        </dt>
                        <dd className="min-w-0 break-words text-text-primary">
                            {pending.startedBy}
                        </dd>
                        <dt className="text-text-secondary">
                            {t('accounts.own_account.started_at')}
                        </dt>
                        <dd className="text-text-primary">
                            <DateText value={pending.startedAt} />
                        </dd>
                        {pending.acceptFrom ? (
                            <>
                                <dt className="text-text-secondary">
                                    {t('accounts.own_account.accept_from')}
                                </dt>
                                <dd className="text-text-primary">
                                    <DateText value={pending.acceptFrom} />
                                </dd>
                            </>
                        ) : null}
                        <dt className="text-text-secondary">
                            {t('accounts.own_account.expires_at')}
                        </dt>
                        <dd className="text-text-primary">
                            <DateText value={pending.expiresAt} />
                        </dd>
                    </dl>
                    <Button
                        variant="secondary"
                        className={`${wrapButton} self-start`}
                        onClick={() => setCancelOpen(true)}
                    >
                        {t('accounts.own_account.cancel')}
                    </Button>
                    <ConfirmDialog
                        open={cancelOpen}
                        onOpenChange={setCancelOpen}
                        tone="danger"
                        title={t('accounts.own_account.cancel_title', {
                            name,
                        })}
                        description={t('accounts.own_account.cancel_body')}
                        confirmLabel={t('accounts.own_account.cancel')}
                        cancelLabel={t('accounts.own_account.go_back')}
                        busy={busy}
                        onConfirm={() =>
                            send(
                                { method: 'delete', url: pending.cancelUrl },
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
                </AccountCard>
            ) : null}
            {start ? (
                <AccountCard title={t('accounts.own_account.form_title')}>
                    <form
                        noValidate
                        onSubmit={submit}
                        className="flex flex-col gap-4"
                    >
                        <FormField
                            label={t('accounts.own_account.phone')}
                            hint={t('accounts.own_account.phone_hint', {
                                name,
                            })}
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
                        <Button
                            type="submit"
                            className={`${wrapButton} self-start`}
                        >
                            {t('accounts.own_account.continue')}
                        </Button>
                    </form>
                    <NumberConfirmDialog
                        open={confirming}
                        onOpenChange={setConfirming}
                        phone={phone.value}
                        description={t('accounts.own_account.confirm_body', {
                            name,
                        })}
                        confirmLabel={t('accounts.own_account.start')}
                        busy={busy}
                        onConfirm={() => {
                            if (phone.value === null) {
                                return;
                            }

                            send(
                                {
                                    method: 'post',
                                    url: start,
                                    data: {
                                        phone: phone.value,
                                        confirmed: true,
                                    },
                                },
                                {
                                    onSuccess: close,
                                    onError: close,
                                    onDeferred: close,
                                },
                            );
                        }}
                    >
                        <LimitLine sending={busy} />
                    </NumberConfirmDialog>
                </AccountCard>
            ) : null}
            <div className="flex flex-col items-start gap-1">
                <Button asChild variant="secondary" className={wrapButton}>
                    <Link href={props.actions.back}>
                        {t('accounts.own_account.keep')}
                    </Link>
                </Button>
                <p className="text-small text-text-secondary">
                    {t('accounts.own_account.ask_again', {
                        n: ASK_AGAIN_DAYS,
                    })}
                </p>
            </div>
        </AccountPage>
    );
}
