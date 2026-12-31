// A discount code and "use my tokens", below the lines of the price (plan-WP-14, price step). What they take off stands in the lines.
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { FormField } from '@/kit/forms/form-field';
import { Switch } from '@/kit/forms/switch';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { Price } from './use-price';

export function PriceChoices({
    price,
    typed,
    onType,
    disabled,
}: {
    price: Price;
    /** The code in the field that is not in the sum yet. */
    typed: string;
    onType: (typed: string) => void;
    disabled: boolean;
}) {
    const { t } = useI18n();
    const { money, number, date } = useFormat();
    const { discount, wish, asking, codeError, lost, ask } = price;

    if (discount === null) {
        return null;
    }

    const { code, freeTokens, firstEnd } = discount;

    return (
        <div className="flex min-w-0 flex-col gap-4 empty:hidden">
            {code !== null ? (
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="min-w-0 text-body wrap-anywhere text-text-primary">
                        {discount.codeTaka === 0
                            ? t('payments.pay.code.on_nothing', { code })
                            : t('payments.pay.code.on', {
                                  code,
                                  taka: money(discount.codeTaka),
                              })}
                    </p>
                    <Button
                        variant="secondary"
                        className={wrapButton}
                        loading={asking}
                        disabled={disabled}
                        onClick={() => ask({ ...wish, code: null })}
                    >
                        {t('payments.pay.code.off')}
                    </Button>
                </div>
            ) : discount.takesCodes ? (
                <form
                    noValidate
                    className="flex flex-col items-start gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (typed.trim() !== '' && !asking && !disabled) {
                            ask({ ...wish, code: typed.trim() });
                        }
                    }}
                >
                    <FormField
                        label={t('payments.pay.code.label')}
                        error={codeError ?? undefined}
                        optional
                        disabled={disabled}
                        className="w-full max-w-sm"
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                value={typed}
                                onChange={(event) => onType(event.target.value)}
                                autoComplete="off"
                                autoCapitalize="characters"
                                spellCheck={false}
                                maxLength={64}
                            />
                        )}
                    </FormField>
                    <Button
                        type="submit"
                        variant="secondary"
                        className={wrapButton}
                        loading={asking}
                        disabled={disabled || typed.trim() === ''}
                    >
                        {t('payments.pay.code.use')}
                    </Button>
                </form>
            ) : null}
            {freeTokens > 0 ? (
                <p className="text-body text-text-secondary">
                    {t('payments.pay.tokens_free', {
                        tokens: number(freeTokens),
                    })}{' '}
                    {firstEnd === null
                        ? null
                        : firstEnd.tokens === freeTokens
                          ? t('payments.pay.tokens_until', {
                                day: date(firstEnd.at),
                            })
                          : t('payments.pay.tokens_part_until', {
                                tokens: number(firstEnd.tokens),
                                day: date(firstEnd.at),
                            })}
                </p>
            ) : null}
            {discount.mostTokenTaka > 0 || wish.usesTokens ? (
                <Switch
                    label={t('payments.pay.tokens')}
                    hint={t('payments.pay.tokens_worth', {
                        taka: money(discount.mostTokenTaka),
                    })}
                    checked={wish.usesTokens}
                    onCheckedChange={(usesTokens) =>
                        ask({ ...wish, usesTokens })
                    }
                    disabled={disabled || asking}
                />
            ) : null}
            <p
                role="status"
                className="text-body text-text-danger empty:hidden"
            >
                {lost ? t('payments.pay.price_lost') : null}
            </p>
        </div>
    );
}
