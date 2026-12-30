// The account that the earnings of a doctor go to (plan-WP-13 decision 39). It is never shown whole, not
// even to its owner; to change it, all of it is typed again. Money goes to a new account after a wait.
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { useAccountRun, useBusy } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type {
    PayoutAccountPageProps,
    PayoutMethod,
} from '@/types/earnings-pages';
import { EarningsFrame, useProviderName } from './parts';

const WALLETS = ['bkash', 'nagad'] as const;

export default function PayoutAccount(props: PayoutAccountPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const provider = useProviderName();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { account, saveUrl } = props;

    return (
        <EarningsFrame
            title={t('earnings.account.title')}
            problem={props.problem}
            dialog={dialog}
        >
            <Link
                href={props.backUrl}
                className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
            >
                {t('earnings.account.back')}
            </Link>
            {account === null ? null : (
                <AdminCard title={t('earnings.account.now')}>
                    <div className="flex flex-col text-body wrap-anywhere text-text-primary">
                        <p>{account.holder}</p>
                        <p>
                            {t('earnings.account.ends_with', {
                                provider: provider(
                                    account.method,
                                    account.provider,
                                ),
                                last4: account.last4,
                            })}
                        </p>
                        {account.branch === null ? null : (
                            <p>{account.branch}</p>
                        )}
                        {props.changedAt === null ? null : (
                            <p className="text-text-secondary">
                                {t('earnings.account.changed', {
                                    at: format.dateTime(props.changedAt),
                                })}
                            </p>
                        )}
                    </div>
                </AdminCard>
            )}
            {saveUrl === null ? (
                <Alert
                    tone="warning"
                    title={t('earnings.problem.account_stopped')}
                />
            ) : (
                <AccountForm {...props} saveUrl={saveUrl} run={run} />
            )}
        </EarningsFrame>
    );
}

function AccountForm({
    doctorName,
    account,
    waitHours,
    saveUrl,
    run,
}: PayoutAccountPageProps & {
    saveUrl: string;
    run: ReturnType<typeof useAccountRun>['run'];
}) {
    const { t } = useI18n();
    const format = useFormat();
    const errors = usePageErrors();
    const { busy, send } = useBusy(run);
    const [method, setMethod] = useState<PayoutMethod>(
        account?.method ?? 'bank',
    );
    const [wallet, setWallet] = useState<(typeof WALLETS)[number] | null>(null);
    const isBank = method === 'bank';

    const save = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (busy) {
            return;
        }

        const typed = new FormData(event.currentTarget);
        const text = (name: string) => {
            const value = typed.get(name);

            return typeof value === 'string' ? value : '';
        };

        send({
            method: 'put',
            url: saveUrl,
            data: {
                method,
                holder: text('holder'),
                number: text('number'),
                ...(isBank
                    ? { provider: text('provider'), branch: text('branch') }
                    : { provider: wallet }),
            },
        });
    };

    return (
        <AdminCard
            title={t(
                account === null
                    ? 'earnings.account.enter'
                    : 'earnings.account.change',
            )}
            description={t('earnings.account.wait', {
                hours: format.number(waitHours),
            })}
        >
            <form noValidate onSubmit={save} className="flex flex-col gap-5">
                <RadioGroup<PayoutMethod>
                    label={t('earnings.account.method')}
                    value={method}
                    onChange={setMethod}
                    required
                    options={[
                        { value: 'bank', label: t('earnings.account.bank') },
                        { value: 'mfs', label: t('earnings.account.mfs') },
                    ]}
                />
                <FormField
                    label={t('earnings.account.holder')}
                    hint={t('earnings.account.holder_hint', {
                        name: doctorName,
                    })}
                    error={errors.holder}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            name="holder"
                            defaultValue={account?.holder ?? ''}
                            maxLength={120}
                            autoComplete="off"
                        />
                    )}
                </FormField>
                {isBank ? (
                    <>
                        <FormField
                            label={t('earnings.account.bank_name')}
                            error={errors.provider}
                            required
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    name="provider"
                                    defaultValue={
                                        account?.method === 'bank'
                                            ? account.provider
                                            : ''
                                    }
                                    maxLength={120}
                                    autoComplete="off"
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t('earnings.account.branch')}
                            error={errors.branch}
                            required
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    name="branch"
                                    defaultValue={account?.branch ?? ''}
                                    maxLength={120}
                                    autoComplete="off"
                                />
                            )}
                        </FormField>
                    </>
                ) : (
                    <RadioGroup
                        label={t('earnings.account.which_wallet')}
                        value={wallet}
                        onChange={setWallet}
                        error={errors.provider}
                        required
                        options={WALLETS.map((value) => ({
                            value,
                            label: t(`earnings.wallet.${value}`),
                        }))}
                    />
                )}
                <FormField
                    key={method}
                    label={t(
                        isBank
                            ? 'earnings.account.number'
                            : 'earnings.account.mobile',
                    )}
                    hint={t('earnings.account.number_hint')}
                    error={errors.number}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            name="number"
                            inputMode="numeric"
                            maxLength={40}
                            autoComplete="off"
                        />
                    )}
                </FormField>
                <Button
                    type="submit"
                    loading={busy}
                    className="self-start max-sm:w-full"
                >
                    {t('earnings.account.save')}
                </Button>
            </form>
        </AdminCard>
    );
}
