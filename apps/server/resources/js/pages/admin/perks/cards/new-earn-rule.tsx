// A new rule for earning tokens. An empty field means "all"; a doctor is named by the BMDC number.
import { useState } from 'react';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Select } from '@/kit/forms/select';
import type { SelectOption } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { useAdminRun } from '@/kit/layouts/admin-page';
import type { EarnRulesPage } from '@/types/perks-pages';
import { PerkSheet, WholeField, wholeOf } from '../parts';
import type { Fields } from '../parts';

const MOST_TAKA = 100000;
const MOST_TOKENS = 100000;
const KINDS = [
    'scheduled',
    'instant',
    'follow_up',
    'referral',
    'report_followup',
    'alert_followup',
] as const;
const EMPTY = {
    name: '',
    kind: '',
    mode: '',
    speciality: '',
    doctor: '',
    rate: '',
    fixed: '',
    min: '',
    max: '',
    priority: '100',
};

export function NewEarnRule({
    url,
    today,
    specialities,
    run,
    onClose,
}: Pick<EarnRulesPage, 'today' | 'specialities'> & {
    url: string;
    run: ReturnType<typeof useAdminRun>['run'];
    onClose: () => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const [typed, setTyped] = useState(EMPTY);
    const [gives, setGives] = useState<'rate' | 'fixed'>('rate');
    const [from, setFrom] = useState<string | null>(today);
    const [until, setUntil] = useState<string | null>(null);
    const put = (name: keyof typeof EMPTY) => (value: string) =>
        setTyped((now) => ({ ...now, [name]: value }));
    const orAll = (value: string) => (value === '' ? null : value);

    const read = (): { data: Fields } | { wrong: Record<string, string> } => {
        const wrong: Record<string, string> = {};
        const rate = wholeOf(typed.rate, 0, 1000);
        const fixed = wholeOf(typed.fixed, 0, MOST_TOKENS);
        const [min, max] = [
            wholeOf(typed.min, 1, MOST_TAKA),
            wholeOf(typed.max, 1, MOST_TAKA),
        ];
        const priority = wholeOf(typed.priority, 1, 1000);
        const number = gives === 'rate' ? rate : fixed;

        if (typed.name.trim() === '') {
            wrong.name = t('perks_admin.wrong.name');
        }

        if (number === null || Number.isNaN(number)) {
            wrong[gives === 'rate' ? 'tokens_per_taka' : 'fixed_tokens'] = t(
                'perks_admin.wrong.tokens',
                { most: format.number(gives === 'rate' ? 1000 : MOST_TOKENS) },
            );
        }

        for (const [name, value] of [
            ['min_amount_taka', min],
            ['max_amount_taka', max],
        ] as const) {
            if (value !== null && Number.isNaN(value)) {
                wrong[name] = t('perks_admin.wrong.taka', {
                    most: format.money(MOST_TAKA),
                });
            }
        }

        if (min !== null && max !== null && max < min) {
            wrong.max_amount_taka = t('perks_admin.wrong.price_range');
        }

        if (priority === null || Number.isNaN(priority)) {
            wrong.priority = t('perks_admin.wrong.priority');
        }

        if (from === null || from < today) {
            wrong.valid_from = t('perks_admin.wrong.first_day');
        }

        if (from !== null && until !== null && until < from) {
            wrong.valid_to = t('perks_admin.wrong.last_day');
        }

        return Object.keys(wrong).length > 0
            ? { wrong }
            : {
                  data: {
                      name: typed.name.trim(),
                      booking_kind: orAll(typed.kind),
                      mode: orAll(typed.mode),
                      speciality_id: orAll(typed.speciality),
                      doctor_bmdc: orAll(typed.doctor.trim()),
                      min_amount_taka: min,
                      max_amount_taka: max,
                      gives,
                      tokens_per_taka: gives === 'rate' ? rate : null,
                      fixed_tokens: gives === 'fixed' ? fixed : null,
                      priority,
                      valid_from: from,
                      valid_to: until,
                  },
              };
    };

    const choice = (
        name: 'kind' | 'mode' | 'speciality',
        label: string,
        options: SelectOption[],
        error?: string,
    ) => (
        <FormField label={label} error={error}>
            {(control) => (
                <Select
                    {...control}
                    placeholder={false}
                    value={typed[name]}
                    onChange={(event) => put(name)(event.target.value)}
                    options={[
                        { value: '', label: t('perks_admin.rules.all') },
                        ...options,
                    ]}
                />
            )}
        </FormField>
    );

    return (
        <PerkSheet
            title={t('perks_admin.rules.new')}
            description={t('perks_admin.rules.new_body')}
            submitLabel={t('perks_admin.save')}
            url={url}
            run={run}
            read={read}
            onClose={onClose}
        >
            {(errors) => (
                <>
                    <FormField
                        label={t('perks_admin.field.rule_name')}
                        hint={t('perks_admin.hint.rule_name')}
                        error={errors.name}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={80}
                                autoComplete="off"
                                value={typed.name}
                                onChange={(event) =>
                                    put('name')(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <RadioGroup
                        label={t('perks_admin.field.gives')}
                        name="gives"
                        value={gives}
                        onChange={setGives}
                        options={(['rate', 'fixed'] as const).map((one) => ({
                            value: one,
                            label: t(`perks_admin.gives_kind.${one}`),
                        }))}
                    />
                    {gives === 'rate' ? (
                        <WholeField
                            label={t('perks_admin.field.tokens_per_taka')}
                            value={typed.rate}
                            onChange={put('rate')}
                            error={errors.tokens_per_taka}
                            required
                        />
                    ) : (
                        <WholeField
                            label={t('perks_admin.field.fixed_tokens')}
                            value={typed.fixed}
                            onChange={put('fixed')}
                            error={errors.fixed_tokens}
                            required
                        />
                    )}
                    {choice(
                        'kind',
                        t('perks_admin.field.booking_kind'),
                        KINDS.map((one) => ({
                            value: one,
                            label: t(`perks_admin.booking_kind.${one}`),
                        })),
                        errors.booking_kind,
                    )}
                    {choice(
                        'mode',
                        t('perks_admin.field.mode'),
                        (['video', 'audio'] as const).map((one) => ({
                            value: one,
                            label: t(`perks_admin.mode.${one}`),
                        })),
                        errors.mode,
                    )}
                    {choice(
                        'speciality',
                        t('perks_admin.field.speciality'),
                        specialities.map((one) => ({
                            value: one.id,
                            label: one.name,
                        })),
                        errors.speciality_id,
                    )}
                    <FormField
                        label={t('perks_admin.field.doctor_bmdc')}
                        hint={t('perks_admin.hint.doctor_bmdc')}
                        error={errors.doctor_bmdc}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                lang="en"
                                maxLength={40}
                                autoComplete="off"
                                value={typed.doctor}
                                onChange={(event) =>
                                    put('doctor')(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <WholeField
                        label={t('perks_admin.field.min_amount')}
                        hint={t('perks_admin.hint.any_price')}
                        value={typed.min}
                        onChange={put('min')}
                        error={errors.min_amount_taka}
                    />
                    <WholeField
                        label={t('perks_admin.field.max_amount')}
                        hint={t('perks_admin.hint.any_price')}
                        value={typed.max}
                        onChange={put('max')}
                        error={errors.max_amount_taka}
                    />
                    <WholeField
                        label={t('perks_admin.field.priority')}
                        hint={t('perks_admin.hint.priority')}
                        value={typed.priority}
                        onChange={put('priority')}
                        error={errors.priority}
                        required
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
                                min={today}
                                value={from}
                                onValueChange={(result) =>
                                    setFrom(result.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('perks_admin.field.valid_to')}
                        hint={t('perks_admin.hint.no_last_day')}
                        error={errors.valid_to}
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
                </>
            )}
        </PerkSheet>
    );
}
