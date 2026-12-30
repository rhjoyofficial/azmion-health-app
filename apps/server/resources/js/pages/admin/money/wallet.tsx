// The wallet of whoever paid, changed by hand (plan-WP-13 decision 30): goodwill goes in, a mistake comes out again.
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/kit/actions/button';
import { FormField } from '@/kit/forms/form-field';
import { MoneyInput } from '@/kit/forms/money-input';
import { RadioGroup } from '@/kit/forms/radio-group';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { PayerWallet } from '@/types/payment-pages';
import { DecisionDialog } from './parts';
import type { Decide } from './parts';

export function AdjustWallet({
    url,
    wallet,
    decide,
}: {
    url: string;
    wallet: PayerWallet;
    decide: Decide;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [direction, setDirection] = useState<'up' | 'down'>('up');
    const [taka, setTaka] = useState<number | null>(null);
    const [checked, setChecked] = useState(false);
    const [asking, setAsking] = useState(false);
    const isTooMuch = direction === 'down' && (taka ?? 0) > wallet.freeTaka;
    const isRight = taka !== null && taka >= 1 && !isTooMuch;
    const goOn = (event: FormEvent) => {
        event.preventDefault();
        setChecked(true);

        if (isRight) {
            decide.reset();
            setAsking(true);
        }
    };

    return (
        <AdminCard title={t('money_office.wallet.title')}>
            <div className="flex flex-col gap-1 text-body text-text-primary">
                <p>
                    {t('money_office.wallet.has', {
                        taka: format.money(wallet.freeTaka),
                    })}
                </p>
                <p className="text-text-secondary">
                    {t('money_office.hand.alone_up_to', {
                        taka: format.money(wallet.aloneUpToTaka),
                    })}
                </p>
            </div>
            <form
                noValidate
                onSubmit={goOn}
                className="flex flex-col items-start gap-4"
            >
                <RadioGroup
                    label={t('money_office.wallet.which')}
                    name="direction"
                    value={direction}
                    onChange={setDirection}
                    options={(['up', 'down'] as const).map((one) => ({
                        value: one,
                        label: t(`money_office.wallet.${one}`),
                    }))}
                />
                <FormField
                    label={t('money_office.wallet.taka')}
                    required
                    error={
                        !checked || isRight
                            ? undefined
                            : isTooMuch
                              ? t('money_office.wallet.too_much', {
                                    taka: format.money(wallet.freeTaka),
                                })
                              : t('money_office.wallet.taka_wrong')
                    }
                    className="w-full sm:max-w-72"
                >
                    {(control) => (
                        <MoneyInput
                            {...control}
                            value={taka}
                            onValueChange={(result) => setTaka(result.value)}
                        />
                    )}
                </FormField>
                <Button
                    type="submit"
                    variant="secondary"
                    className="max-sm:w-full"
                >
                    {t('money_office.wallet.go')}
                </Button>
            </form>
            <DecisionDialog
                decide={decide}
                open={asking}
                onOpenChange={setAsking}
                tone={direction === 'down' ? 'danger' : 'confirm'}
                title={t(`money_office.wallet.${direction}_title`, {
                    taka: format.money(taka ?? 0),
                })}
                description={t('money_office.wallet.body')}
                confirmLabel={t('money_office.wallet.go')}
                onConfirm={(note) =>
                    decide.send(
                        url,
                        { direction, taka, note: note ?? '' },
                        () => setAsking(false),
                    )
                }
            />
        </AdminCard>
    );
}
