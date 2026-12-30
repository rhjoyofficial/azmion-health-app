// Another account for a doctor who has left (plan-WP-13, "Departures of WP-13c"): that login opens no page any
// more, so finance types it and says how the person was checked. A second person agrees on the first page.
import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import type { LeftDoctorRow } from '@/types/payout-pages';
import { DecisionDialog } from './parts';
import type { Decide } from './parts';

const WALLETS = ['bkash', 'nagad'] as const;
const nothing = { holder: '', provider: '', branch: '', number: '' };

export function LeftAccount({
    row,
    decide,
    onClose,
}: {
    row: LeftDoctorRow;
    decide: Decide;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const { errors: refusals } = usePage().props;
    // The refusals of the last press only: a new dialog starts clean.
    const errors: Record<string, string | undefined> =
        decide.problem === undefined ? {} : (refusals ?? {});
    const [method, setMethod] = useState<'bank' | 'mfs'>('bank');
    const [wallet, setWallet] = useState<(typeof WALLETS)[number] | null>(null);
    const [typed, setTyped] = useState(nothing);
    const isBank = method === 'bank';
    const field = (
        name: keyof typeof nothing,
        label: string,
        hint?: string,
    ) => (
        <FormField label={label} hint={hint} error={errors[name]} required>
            {(control) => (
                <TextInput
                    {...control}
                    value={typed[name]}
                    maxLength={name === 'number' ? 40 : 120}
                    inputMode={name === 'number' ? 'numeric' : undefined}
                    autoComplete="off"
                    onChange={(event) =>
                        setTyped({ ...typed, [name]: event.target.value })
                    }
                />
            )}
        </FormField>
    );

    return (
        <DecisionDialog
            decide={decide}
            note
            noteLabel={t('money_office.left_account.note')}
            noteHint={t('money_office.left_account.note_hint')}
            open
            onOpenChange={onClose}
            tone="confirm"
            title={t('money_office.left_account.title')}
            description={t('money_office.left_account.body')}
            confirmLabel={t('money_office.left_account.ask')}
            onConfirm={(note) => {
                if (row.changeAccountUrl !== null) {
                    decide.send(
                        row.changeAccountUrl,
                        {
                            method,
                            holder: typed.holder,
                            provider: isBank ? typed.provider : wallet,
                            ...(isBank ? { branch: typed.branch } : {}),
                            number: typed.number,
                            note: note ?? '',
                        },
                        onClose,
                    );
                }
            }}
        >
            <p className="text-body-strong wrap-anywhere text-text-primary">
                {row.doctorName}
            </p>
            <RadioGroup<'bank' | 'mfs'>
                label={t('money_office.left_account.method')}
                value={method}
                onChange={setMethod}
                required
                options={[
                    {
                        value: 'bank',
                        label: t('money_office.left_account.bank'),
                    },
                    { value: 'mfs', label: t('money_office.left_account.mfs') },
                ]}
            />
            {field('holder', t('money_office.left_account.holder'))}
            {isBank ? (
                <>
                    {field(
                        'provider',
                        t('money_office.left_account.bank_name'),
                    )}
                    {field('branch', t('money_office.left_account.branch'))}
                </>
            ) : (
                <RadioGroup
                    label={t('money_office.left_account.which_wallet')}
                    value={wallet}
                    onChange={setWallet}
                    error={errors.provider}
                    required
                    options={WALLETS.map((value) => ({
                        value,
                        label: t(`money_office.account.${value}`),
                    }))}
                />
            )}
            {field(
                'number',
                t(
                    isBank
                        ? 'money_office.left_account.number'
                        : 'money_office.left_account.mobile',
                ),
            )}
        </DecisionDialog>
    );
}
