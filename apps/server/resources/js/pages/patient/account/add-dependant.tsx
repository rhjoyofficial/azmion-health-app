// PA-87 Add dependant (plan-WP-08 decisions 11 and 13): a child, or an adult who permits it (an
// elderly parent with no phone, say). The dependant has no sign-in, so the adult ticks the two
// sign-up texts for them; for a person at or over the own-account age the declaration
// "{name} has agreed that I manage their health care on {brand}" is required too, and the version
// of each text shown goes with the form. Without a group the same form creates the group first.
import { useState } from 'react';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import {
    AccountCard,
    AccountPage,
    useBusy,
    usePlainRun,
} from '@/kit/accounts/account-page';
import {
    ConsentTextBlock,
    consentTextPayload,
    useConsentTicks,
} from '@/kit/accounts/consent-text';
import {
    PersonFields,
    checkPersonDraft,
    emptyPersonDraft,
    personFieldIds,
    personPayload,
    youngerThan,
} from '@/kit/accounts/person-fields';
import type {
    PersonErrors,
    PersonFieldKey,
} from '@/kit/accounts/person-fields';
import { SeenBy, besideNames } from '@/kit/accounts/seen-by';
import { usePageErrors } from '@/kit/auth/code-step';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { useI18n } from '@/kit/i18n/i18n';
import { useBrand } from '@/kit/navigation/brand-logo';
import type {
    AddDependantPageProps,
    Relationship,
} from '@/types/accounts-pages';

const fields: PersonFieldKey[] = [
    'name',
    'birth_date',
    'sex',
    'upazila_id',
    'preferred_language',
    'blood_group',
];

const relationships: Relationship[] = [
    'son',
    'daughter',
    'father',
    'mother',
    'grandparent',
    'grandchild',
    'spouse',
    'sibling',
    'other',
];

export default function AddDependant(props: AddDependantPageProps) {
    const { t } = useI18n();
    const brand = useBrand();
    const serverErrors = usePageErrors();
    const { busy, send } = useBusy(usePlainRun());
    const [draft, setDraft] = useState(() => emptyPersonDraft(props.languages));
    const [relationship, setRelationship] = useState('');
    // Ticks belong to the version of the text shown (useConsentTicks says why).
    const declaration = besideNames(props.declaration, props.seenBy);
    const { ticks, setTick } = useConsentTicks([
        ...props.documents,
        declaration,
    ]);
    const declared = ticks[props.declaration.key] === true;
    const [clientErrors, setClientErrors] = useState<PersonErrors>({});
    const [submits, setSubmits] = useState(0);
    // At or over the own-account age the person must have agreed themselves (decision 13).
    const needsDeclaration =
        draft.birth.value !== null &&
        !youngerThan(draft.birth.value, props.ownAccountAge);
    const dependant =
        draft.name.trim() || t('accounts.declaration.this_person');
    const required = props.documents.filter((document) => document.required);
    const errorKeys = [
        ...fields,
        'relationship',
        ...props.documents.map((document) => document.key),
        'ticks',
        'declaration',
        'versions',
    ];
    const errors: PersonErrors = Object.fromEntries(
        errorKeys.map((key) => [key, clientErrors[key] ?? serverErrors[key]]),
    );

    return (
        <AccountPage
            title={t('accounts.add_dependant.title')}
            failedWrite="create"
            back={{
                href: props.actions.back,
                label: t('accounts.member.back'),
            }}
            intro={
                props.group
                    ? t('accounts.add_dependant.joins', {
                          group: props.group.name,
                      })
                    : t('accounts.add_dependant.creates_group')
            }
        >
            <form
                noValidate
                className="flex flex-col gap-6"
                onSubmit={(event) => {
                    event.preventDefault();

                    const found = checkPersonDraft(t, draft, fields);

                    if (relationship === '') {
                        found.relationship = t(
                            'accounts.add_dependant.relation_required',
                        );
                    }

                    for (const document of required) {
                        if (ticks[document.key] !== true) {
                            found[document.key] = t(
                                'accounts.add_dependant.tick_required',
                            );
                        }
                    }

                    if (needsDeclaration && !declared) {
                        found.declaration = t('accounts.declaration.required');
                    }

                    setClientErrors(found);
                    setSubmits((count) => count + 1);

                    if (Object.keys(found).length > 0) {
                        return;
                    }

                    const consent = consentTextPayload(props.documents, ticks);

                    send({
                        method: 'post',
                        url: props.actions.submit,
                        data: {
                            ...personPayload(draft, fields),
                            relationship,
                            ticks: consent.ticks,
                            // The declaration's version goes along only when it was asked for.
                            versions: needsDeclaration
                                ? {
                                      ...consent.versions,
                                      [props.declaration.key]:
                                          props.declaration.version,
                                  }
                                : consent.versions,
                            shownLocale: consent.shownLocale,
                            declaration: needsDeclaration && declared,
                            ...(needsDeclaration
                                ? { seen_by: props.seenBy.map((one) => one.id) }
                                : {}),
                        },
                    });
                }}
            >
                <ErrorSummary
                    errors={errors}
                    focusKey={submits}
                    fieldIds={{
                        ...personFieldIds,
                        ...Object.fromEntries(
                            props.documents.map((document) => [
                                document.key,
                                `consent-${document.key}`,
                            ]),
                        ),
                        declaration: `consent-${props.declaration.key}`,
                        // A text changed while the page was open: to the first tick.
                        ticks: `consent-${props.documents[0]?.key}`,
                        versions: `consent-${props.documents[0]?.key}`,
                    }}
                />
                <AccountCard title={t('accounts.add_dependant.who')}>
                    <PersonFields
                        draft={draft}
                        onChange={setDraft}
                        fields={fields}
                        areas={props.areas}
                        languages={props.languages}
                        errors={errors}
                    />
                    <FormField
                        id="relationship"
                        label={t('accounts.add_dependant.relation')}
                        error={errors.relationship}
                        required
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
                </AccountCard>

                <AccountCard
                    title={t('accounts.add_dependant.consent_title')}
                    description={t('accounts.add_dependant.consent_body')}
                >
                    {props.documents.map((document) => (
                        <ConsentTextBlock
                            key={document.key}
                            text={document}
                            checked={ticks[document.key] === true}
                            onCheckedChange={(checked) =>
                                setTick(document, checked)
                            }
                            error={errors[document.key] ?? errors.ticks}
                        />
                    ))}
                    {needsDeclaration ? (
                        <ConsentTextBlock
                            text={props.declaration}
                            label={t('accounts.declaration.label', {
                                name: dependant,
                                brand: brand.name,
                            })}
                            checked={declared}
                            onCheckedChange={(checked) =>
                                setTick(declaration, checked)
                            }
                            error={errors.declaration ?? errors.versions}
                        >
                            <p className="text-body text-text-secondary">
                                {t('accounts.declaration.why', {
                                    years: props.ownAccountAge,
                                })}
                            </p>
                            <SeenBy name={dependant} people={props.seenBy} />
                        </ConsentTextBlock>
                    ) : null}
                </AccountCard>

                <LimitLine sending={busy} />
                <Button type="submit" loading={busy} className="self-start">
                    {t('accounts.add_dependant.submit')}
                </Button>
            </form>
        </AccountPage>
    );
}
