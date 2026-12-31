// A new discount code. Before it is saved the form says what it can cost, and what we give away on one
// consult when every discount of ours comes together.
import { useState } from 'react';
import { Alert } from '@/kit/feedback/alert';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { useAdminRun } from '@/kit/layouts/admin-page';
import type { CouponExample, PerkPurpose } from '@/types/perks-pages';
import { PerkSheet, PurposeField, WholeField, wholeOf } from '../parts';
import type { Fields } from '../parts';

const CODE = /^[A-Z0-9]{6,20}$/;
const MOST_TAKA = 100000;

type Kind = 'fixed' | 'percent';

/** What we would give away on the consult of the example, with the best step, this code and as many tokens as we take. */
export function givenAway(
    { listTaka, stepTaka, tokensBp }: CouponExample,
    couponTaka: number,
): number {
    const left = listTaka - stepTaka;
    const coupon = Math.min(couponTaka, left);

    return stepTaka + coupon + Math.floor(((left - coupon) * tokensBp) / 10000);
}

export function NewCoupon({
    url,
    today,
    example,
    aloneUpToTaka,
    run,
    onClose,
}: {
    url: string;
    today: string;
    example: CouponExample;
    aloneUpToTaka: number;
    run: ReturnType<typeof useAdminRun>['run'];
    onClose: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [code, setCode] = useState('');
    const [kind, setKind] = useState<Kind>('fixed');
    const [number, setNumber] = useState({
        taka: '',
        percent: '',
        most: '',
        minSpend: '',
        uses: '',
        usesEach: '1',
    });
    const [from, setFrom] = useState<string | null>(today);
    const [until, setUntil] = useState<string | null>(null);
    const [appliesTo, setAppliesTo] = useState<PerkPurpose[]>(['booking']);
    const put = (name: keyof typeof number) => (value: string) =>
        setNumber((now) => ({ ...now, [name]: value }));

    const taka = wholeOf(number.taka, 1, MOST_TAKA);
    const percent = wholeOf(number.percent, 1, 100);
    const most = wholeOf(number.most, 1, MOST_TAKA);
    const uses = wholeOf(number.uses, 1, 1000000);
    const each = kind === 'fixed' ? taka : most;
    const total = (each ?? Number.NaN) * (uses ?? Number.NaN);
    const onExample =
        kind === 'fixed'
            ? (taka ?? Number.NaN)
            : Math.min(
                  Math.round(
                      (example.listTaka * (percent ?? Number.NaN)) / 100,
                  ),
                  most ?? Number.NaN,
              );
    const given = givenAway(example, onExample);

    const read = (): { data: Fields } | { wrong: Record<string, string> } => {
        const wrong: Record<string, string> = {};
        const word = code.trim().toUpperCase();
        const need = (name: string, value: number | null, words: string) => {
            if (value === null || Number.isNaN(value)) {
                wrong[name] = words;
            }
        };

        if (word !== '' && !CODE.test(word)) {
            wrong.code = t('perks_admin.wrong.code');
        }

        const wrongTaka = t('perks_admin.wrong.taka', {
            most: format.money(MOST_TAKA),
        });

        if (kind === 'fixed') {
            need('value_taka', taka, wrongTaka);
        } else {
            need('value_bp', percent, t('perks_admin.wrong.percent'));
            need('max_discount_taka', most, wrongTaka);
        }

        const minSpend = wholeOf(number.minSpend, 0, MOST_TAKA) ?? 0;
        const usesEach = wholeOf(number.usesEach, 1, 100);
        need('min_spend_taka', minSpend, wrongTaka);
        need('max_uses', uses, t('perks_admin.wrong.uses'));
        need('max_uses_per_user', usesEach, t('perks_admin.wrong.uses_each'));

        if (from === null) {
            wrong.valid_from = t('perks_admin.wrong.day');
        }

        if (until === null || (from !== null && until < from)) {
            wrong.valid_to = t('perks_admin.wrong.last_day');
        }

        if (appliesTo.length === 0) {
            wrong.applies_to = t('perks_admin.wrong.applies_to');
        }

        return Object.keys(wrong).length > 0
            ? { wrong }
            : {
                  data: {
                      code: word === '' ? null : word,
                      kind,
                      value_taka: kind === 'fixed' ? taka : null,
                      value_bp:
                          kind === 'percent' ? (percent ?? 0) * 100 : null,
                      max_discount_taka: kind === 'percent' ? most : null,
                      min_spend_taka: minSpend,
                      applies_to: appliesTo,
                      valid_from: from,
                      valid_to: until,
                      max_uses: uses,
                      max_uses_per_user: usesEach,
                  },
              };
    };

    return (
        <PerkSheet
            title={t('perks_admin.coupons.new')}
            description={t('perks_admin.coupons.new_body')}
            submitLabel={t('perks_admin.coupons.save')}
            url={url}
            run={run}
            read={read}
            onClose={onClose}
        >
            {(errors) => (
                <>
                    <FormField
                        label={t('perks_admin.field.code')}
                        hint={t('perks_admin.hint.code')}
                        error={errors.code}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                lang="en"
                                maxLength={20}
                                autoComplete="off"
                                autoCapitalize="characters"
                                value={code}
                                onChange={(event) =>
                                    setCode(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <RadioGroup
                        label={t('perks_admin.field.kind')}
                        name="kind"
                        value={kind}
                        onChange={setKind}
                        options={(['fixed', 'percent'] as const).map((one) => ({
                            value: one,
                            label: t(`perks_admin.kind.${one}`),
                        }))}
                    />
                    {kind === 'fixed' ? (
                        <WholeField
                            label={t('perks_admin.field.value_taka')}
                            value={number.taka}
                            onChange={put('taka')}
                            error={errors.value_taka}
                            required
                        />
                    ) : (
                        <>
                            <WholeField
                                label={t('perks_admin.field.percent')}
                                value={number.percent}
                                onChange={put('percent')}
                                error={errors.value_bp}
                                required
                            />
                            <WholeField
                                label={t('perks_admin.field.max_discount')}
                                value={number.most}
                                onChange={put('most')}
                                error={errors.max_discount_taka}
                                required
                            />
                        </>
                    )}
                    <WholeField
                        label={t('perks_admin.field.max_uses')}
                        value={number.uses}
                        onChange={put('uses')}
                        error={errors.max_uses}
                        required
                    />
                    <WholeField
                        label={t('perks_admin.field.uses_each')}
                        value={number.usesEach}
                        onChange={put('usesEach')}
                        error={errors.max_uses_per_user}
                        required
                    />
                    <WholeField
                        label={t('perks_admin.field.min_spend_taka')}
                        hint={t('perks_admin.hint.min_spend')}
                        value={number.minSpend}
                        onChange={put('minSpend')}
                        error={errors.min_spend_taka}
                    />
                    <PurposeField
                        value={appliesTo}
                        onChange={setAppliesTo}
                        error={errors.applies_to}
                    />
                    <FormField
                        label={t('perks_admin.field.valid_from')}
                        error={errors.valid_from}
                        required
                    >
                        {(control) => (
                            <DateInput
                                {...control}
                                today={today}
                                value={from}
                                onValueChange={(result) =>
                                    setFrom(result.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('perks_admin.field.valid_to')}
                        error={errors.valid_to}
                        required
                    >
                        {(control) => (
                            <DateInput
                                {...control}
                                today={today}
                                min={today}
                                value={until}
                                onValueChange={(result) =>
                                    setUntil(result.value)
                                }
                            />
                        )}
                    </FormField>
                    {Number.isNaN(total) ? null : (
                        <p className="text-body text-text-primary">
                            {t(
                                total > aloneUpToTaka
                                    ? 'perks_admin.can_cost_two'
                                    : 'perks_admin.can_cost',
                                { taka: format.money(total) },
                            )}
                        </p>
                    )}
                    {Number.isNaN(given) ? null : (
                        <Alert
                            tone={given > example.ourTaka ? 'danger' : 'info'}
                            title={t(
                                given > example.ourTaka
                                    ? 'perks_admin.example_too_much'
                                    : 'perks_admin.example',
                                {
                                    list: format.money(example.listTaka),
                                    given: format.money(given),
                                    ours: format.money(example.ourTaka),
                                },
                            )}
                        />
                    )}
                </>
            )}
        </PerkSheet>
    );
}
