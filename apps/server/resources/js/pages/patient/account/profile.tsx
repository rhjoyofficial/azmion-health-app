// PA-84 Me and PA-85 Edit profile (WB-27 profile tab, plan-WP-08 decisions 5 to 9): the viewer's own
// person. How complete the profile is and what is missing, the profile form (only the fields the
// server lets the viewer edit, sent with the row version so a stale save is refused), the phone
// number's way to the security page, NID and address behind a fresh step-up, allergies and
// conditions. Every URL comes from the props.
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import {
    AccountCard,
    AccountPage,
    SavedNote,
    useAccountRun,
    useBusy,
} from '@/kit/accounts/account-page';
import { CompletenessBar } from '@/kit/accounts/completeness-bar';
import { AllergyList, ConditionList } from '@/kit/accounts/health-lists';
import { IdentityCard } from '@/kit/accounts/identity-card';
import {
    PersonFields,
    checkPersonDraft,
    fieldsOf,
    personFieldIds,
    personPayload,
    usePersonForm,
} from '@/kit/accounts/person-fields';
import type { PersonErrors } from '@/kit/accounts/person-fields';
import { PersonSummary, useAgeAndSex } from '@/kit/accounts/person-summary';
import { usePageErrors } from '@/kit/auth/code-step';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { useI18n } from '@/kit/i18n/i18n';
import type { ProfilePageProps } from '@/types/accounts-pages';

export default function Profile(props: ProfilePageProps) {
    const { t } = useI18n();
    const { person, editable, actions } = props;
    const serverErrors = usePageErrors();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { busy, send } = useBusy(run);
    const ageAndSex = useAgeAndSex();
    const fields = fieldsOf(editable);
    // The values and the version they came with are one snapshot (usePersonForm says why).
    const form = usePersonForm(person, props.areas, props.version);
    const { draft } = form;
    const [clientErrors, setClientErrors] = useState<PersonErrors>({});
    const [submits, setSubmits] = useState(0);
    const [saved, setSaved] = useState(false);
    // Only the errors of this form go in its summary; `form` and `stale_write` are the frame's.
    const fieldErrors: PersonErrors = Object.fromEntries(
        fields.map((field) => [
            field,
            clientErrors[field] ?? serverErrors[field],
        ]),
    );
    const mayEditIdentity =
        editable.includes('nid') || editable.includes('address');
    const dataRights = props.tabs.find((tab) => tab.key === 'data_rights');

    return (
        <AccountPage
            title={t('accounts.profile.title')}
            tabs={props.tabs}
            activeTab="profile"
            problem={props.problem}
            dialog={dialog}
        >
            <AccountCard
                title={person.name}
                description={ageAndSex(person.age, person.sex)}
            >
                <CompletenessBar
                    pct={person.completenessPct}
                    missing={person.missingFields}
                />
            </AccountCard>

            <AccountCard title={t('accounts.profile.details')}>
                <PersonSummary
                    person={person}
                    areas={props.areas}
                    hide={fields}
                />
                {fields.length > 0 ? (
                    <form
                        key={form.serial}
                        noValidate
                        className="flex flex-col gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();

                            const found = checkPersonDraft(t, draft, fields, {
                                // Checked only when the birth date itself changes (decision 5).
                                ownAccountAge:
                                    draft.birth.value === form.startBirthDate
                                        ? undefined
                                        : props.ownAccountAge,
                            });

                            setSaved(false);
                            setClientErrors(found);
                            setSubmits((count) => count + 1);

                            if (Object.keys(found).length > 0) {
                                return;
                            }

                            send(
                                {
                                    method: 'put',
                                    url: actions.saveProfile,
                                    data: {
                                        ...personPayload(draft, fields),
                                        version: form.version,
                                    },
                                },
                                {
                                    // Saved: what came back is the new start.
                                    onSuccess: (page) => {
                                        const fresh =
                                            page.props as unknown as ProfilePageProps;

                                        form.restart(
                                            fresh.person,
                                            fresh.areas,
                                            fresh.version,
                                        );
                                        setSaved(true);
                                    },
                                },
                            );
                        }}
                    >
                        <ErrorSummary
                            errors={fieldErrors}
                            focusKey={submits}
                            fieldIds={personFieldIds}
                        />
                        <PersonFields
                            draft={draft}
                            onChange={(next) => {
                                setSaved(false);
                                form.setDraft(next);
                            }}
                            fields={fields}
                            areas={props.areas}
                            languages={props.languages}
                            errors={fieldErrors}
                        />
                        <SavedNote shown={saved} />
                        <LimitLine sending={busy} />
                        <Button
                            type="submit"
                            loading={busy}
                            className="self-start"
                        >
                            {t('common.actions.save')}
                        </Button>
                    </form>
                ) : null}
            </AccountCard>

            <AccountCard
                title={t('accounts.profile.phone')}
                description={t('accounts.profile.phone_body')}
            >
                <Link
                    href={actions.changePhone}
                    className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                >
                    {t('accounts.profile.change_phone')}
                </Link>
            </AccountCard>

            <AccountCard
                title={t('accounts.identity.title')}
                description={t('accounts.identity.intro')}
            >
                <IdentityCard
                    nidMasked={person.nidMasked}
                    address={person.address}
                    showUrl={actions.showNid}
                    saveUrl={mayEditIdentity ? actions.saveIdentity : null}
                    run={run}
                />
            </AccountCard>

            <AccountCard
                title={t('accounts.health.allergy.title')}
                description={t('accounts.health.allergy.intro')}
            >
                <AllergyList
                    rows={person.allergies}
                    addUrl={
                        editable.includes('allergies')
                            ? actions.addAllergy
                            : null
                    }
                    run={run}
                    correctionHref={dataRights?.href}
                />
            </AccountCard>

            <AccountCard
                title={t('accounts.health.condition.title')}
                description={t('accounts.health.condition.intro')}
            >
                <ConditionList
                    rows={person.conditions}
                    addUrl={
                        editable.includes('conditions')
                            ? actions.addCondition
                            : null
                    }
                    run={run}
                    correctionHref={dataRights?.href}
                />
            </AccountCard>
        </AccountPage>
    );
}
