// The questions to the patient that must be answered before anybody signs (plan-WP-17 decision 7), beside what the profile says and
// what the patient still takes. "Not known" is an answer; no answer is none.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Badge } from '@/kit/display/badge';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { RxFacts, RxPatient } from '@/types/prescriptions-pages';
import { AGE_YEARS, isWithin, readWhole } from './new-line';

/** One allergy in each line. Nothing is cut off here: what is too long the server says in words. */
const linesOf = (text: string) =>
    text
        .split('\n')
        .map((one) => one.trim())
        .filter(Boolean);

export function FactsCard({
    patient,
    facts,
    allergyUrl,
    onChange,
    onProfileChanged,
}: {
    patient: RxPatient;
    facts: RxFacts;
    allergyUrl: string;
    onChange: (facts: RxFacts) => void;
    onProfileChanged: () => void;
}) {
    const { t } = useI18n();
    const [said, setSaid] = useState(facts.allergies.said.join('\n'));
    const [weight, setWeight] = useState(facts.weight.kg ?? '');
    const [age, setAge] = useState(
        facts.age_years === null ? '' : String(facts.age_years),
    );
    const years = readWhole(age);
    const kg = applyDigits(weight, 'latin').trim().replace(',', '.');
    const isWeight = /^[1-9]\d{0,2}(\.\d)?$/.test(kg);

    return (
        <div className="flex flex-col gap-6">
            <ProfileAllergies patient={patient} />
            <RadioGroup
                label={t('rx_page.facts.allergies')}
                required
                value={facts.allergies.answer}
                onChange={(answer) =>
                    onChange({
                        ...facts,
                        allergies: {
                            answer,
                            said: answer === 'these' ? linesOf(said) : [],
                        },
                    })
                }
                options={(['none', 'these', 'could_not_ask'] as const).map(
                    (value) => ({
                        value,
                        label: t(`rx_page.facts.allergies_${value}`),
                    }),
                )}
            />
            {facts.allergies.answer === 'these' ? (
                <div className="flex flex-col gap-3">
                    <FormField
                        label={t('rx_page.facts.said')}
                        hint={t('rx_page.facts.said_hint')}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={3}
                                value={said}
                                onChange={(event) => {
                                    setSaid(event.target.value);
                                    onChange({
                                        ...facts,
                                        allergies: {
                                            answer: 'these',
                                            said: linesOf(event.target.value),
                                        },
                                    });
                                }}
                            />
                        )}
                    </FormField>
                    <AddToProfile
                        words={facts.allergies.said.filter(
                            (one) =>
                                !patient.allergies.some(
                                    ({ words }) =>
                                        words.toLowerCase() ===
                                        one.toLowerCase(),
                                ),
                        )}
                        url={allergyUrl}
                        onAdded={onProfileChanged}
                    />
                </div>
            ) : null}
            {patient.asked.age ? (
                <FormField
                    label={t('rx_page.facts.age')}
                    hint={t('rx_page.facts.age_hint')}
                    error={
                        age.trim() === ''
                            ? undefined
                            : years === null
                              ? t('rx_page.need.amount_unreadable')
                              : isWithin(years, AGE_YEARS)
                                ? undefined
                                : t('rx_page.need.between', {
                                      min: AGE_YEARS[0],
                                      max: AGE_YEARS[1],
                                  })
                    }
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            inputMode="numeric"
                            maxLength={3}
                            value={age}
                            onChange={(event) => {
                                setAge(event.target.value);
                                onChange({
                                    ...facts,
                                    age_years: readWhole(event.target.value),
                                });
                            }}
                        />
                    )}
                </FormField>
            ) : null}
            {patient.asked.pregnancy ? (
                <RadioGroup
                    label={t('rx_page.facts.pregnancy')}
                    hint={t('rx_page.facts.pregnancy_hint')}
                    required
                    value={facts.pregnancy}
                    onChange={(pregnancy) => onChange({ ...facts, pregnancy })}
                    options={(['yes', 'no', 'not_known'] as const).map(
                        (value) => ({
                            value,
                            label: t(`rx_page.facts.${value}`),
                        }),
                    )}
                />
            ) : null}
            {patient.asked.weight ? (
                <div className="flex flex-col gap-3">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField
                            label={t('rx_page.facts.weight')}
                            hint={t('rx_page.facts.weight_hint')}
                            error={
                                weight.trim() !== '' && !isWeight
                                    ? t('rx_page.need.amount_unreadable')
                                    : undefined
                            }
                            disabled={facts.weight.not_known}
                            required
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    inputMode="decimal"
                                    maxLength={5}
                                    value={weight}
                                    onChange={(event) => {
                                        const text = applyDigits(
                                            event.target.value,
                                            'latin',
                                        )
                                            .trim()
                                            .replace(',', '.');
                                        setWeight(event.target.value);
                                        onChange({
                                            ...facts,
                                            weight: {
                                                ...facts.weight,
                                                kg: /^[1-9]\d{0,2}(\.\d)?$/.test(
                                                    text,
                                                )
                                                    ? text
                                                    : null,
                                            },
                                        });
                                    }}
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t('rx_page.facts.weight_by')}
                            optional
                            disabled={facts.weight.not_known}
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    maxLength={80}
                                    value={facts.weight.said_by ?? ''}
                                    onChange={(event) =>
                                        onChange({
                                            ...facts,
                                            weight: {
                                                ...facts.weight,
                                                said_by:
                                                    event.target.value || null,
                                            },
                                        })
                                    }
                                />
                            )}
                        </FormField>
                    </div>
                    <Checkbox
                        label={t('rx_page.facts.weight_not_known')}
                        checked={facts.weight.not_known}
                        onCheckedChange={(is) => {
                            setWeight('');
                            onChange({
                                ...facts,
                                weight: {
                                    kg: null,
                                    said_by: null,
                                    not_known: is === true,
                                },
                            });
                        }}
                    />
                </div>
            ) : null}
            {patient.running.length > 0 ? (
                <div className="flex flex-col gap-2">
                    <h3 className="text-label text-text-secondary">
                        {t('rx_page.facts.running')}
                    </h3>
                    <ul className="flex flex-col gap-1 text-body text-text-primary">
                        {patient.running.map((one) => (
                            <li key={`${one.number}-${one.name}`}>
                                {one.number === ''
                                    ? one.name
                                    : `${one.name} (${one.number})`}
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}
        </div>
    );
}

function ProfileAllergies({ patient }: { patient: RxPatient }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <div className="flex flex-col gap-2">
            <h3 className="text-label text-text-secondary">
                {t('rx_page.facts.profile')}
            </h3>
            {patient.allergies.length === 0 ? (
                <p className="text-body text-text-primary">
                    {t('rx_page.facts.profile_none')}
                </p>
            ) : (
                <ul className="flex flex-col gap-2">
                    {patient.allergies.map((one, index) => (
                        <li
                            key={index}
                            className="flex flex-wrap items-center gap-2 text-body text-text-primary"
                        >
                            <span className="text-body-strong wrap-anywhere">
                                {one.words}
                            </span>
                            <span className="text-text-secondary">
                                {t(
                                    one.saidBy === 'doctor'
                                        ? 'rx_page.facts.by_doctor'
                                        : 'rx_page.facts.by_patient',
                                    { date: format.date(one.on) },
                                )}
                            </span>
                            {one.known ? null : (
                                <Badge tone="warning">
                                    {t('rx_page.facts.not_matched')}
                                </Badge>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

function AddToProfile({
    words,
    url,
    onAdded,
}: {
    words: string[];
    url: string;
    onAdded: () => void;
}) {
    const { t } = useI18n();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    if (words.length === 0) {
        return null;
    }

    const add = async (one: string) => {
        setBusy(true);
        setError(null);
        const answer = await requestJson(url, { body: { words: one } });
        setBusy(false);

        if (answer.ok) {
            onAdded();
        } else {
            setError(answer.message ?? t('rx_page.not_known'));
        }
    };

    return (
        <div className="flex flex-col items-start gap-2">
            {words.map((one) => (
                <Button
                    key={one}
                    variant="secondary"
                    size="sm"
                    disabled={busy}
                    onClick={() => void add(one)}
                >
                    {t('rx_page.facts.add', { words: one })}
                </Button>
            ))}
            {error === null ? null : (
                <p role="alert" className="text-body text-text-danger">
                    {error}
                </p>
            )}
        </div>
    );
}
