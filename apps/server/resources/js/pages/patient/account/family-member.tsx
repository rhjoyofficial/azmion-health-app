// PA-86 open member and PA-85 for another person (plan-WP-08 decisions 5, 7, 9, 13 and 48): one page
// for a dependant or an adult of a common group and for a person the viewer cares for. The server
// sends only what this viewer may read (an absent key is simply not shown) and names the fields
// this viewer may edit; a null URL means "not for you". A birth date that makes a dependant an
// adult needs the declaration: the server asks for it (error `declaration`), then the form shows
// the text and sends the tick with the version shown. Every URL comes from the props.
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
import { ConsentTextBlock, useConsentTicks } from '@/kit/accounts/consent-text';
import { SeenBy, besideNames } from '@/kit/accounts/seen-by';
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
import {
    PersonSummary,
    SummaryLine,
    useAgeAndSex,
} from '@/kit/accounts/person-summary';
import { usePageErrors } from '@/kit/auth/code-step';
import { Badge } from '@/kit/display/badge';
import { DateText } from '@/kit/display/text';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { useI18n } from '@/kit/i18n/i18n';
import { useBrand } from '@/kit/navigation/brand-logo';
import type { FamilyMemberPageProps } from '@/types/accounts-pages';

const linkClass =
    'inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4';

export default function FamilyMember(props: FamilyMemberPageProps) {
    const { t } = useI18n();
    const brand = useBrand();
    const { person, membership, actions } = props;
    const serverErrors = usePageErrors();
    const { run, dialog } = useAccountRun(props.stepUp);
    const { busy, send } = useBusy(run);
    const ageAndSex = useAgeAndSex();
    const fields = actions.saveProfile ? fieldsOf(props.editable) : [];
    // The values and the version they came with are one snapshot (usePersonForm says why).
    const form = usePersonForm(person, props.areas, props.version);
    const { draft } = form;
    const [clientErrors, setClientErrors] = useState<PersonErrors>({});
    const [submits, setSubmits] = useState(0);
    const [saved, setSaved] = useState(false);
    const declaration =
        props.declaration && besideNames(props.declaration, props.seenBy);
    // The tick belongs to the version of the declaration and the names shown (useConsentTicks says why).
    const { ticks, setTick, clearTicks } = useConsentTicks(
        declaration ? [declaration] : [],
    );
    const declared =
        props.declaration !== null && ticks[props.declaration.key] === true;
    // The server asks for the declaration when the new birth date reaches the own-account age. The
    // question belongs to the birth date it was asked for: a corrected slip of the year takes it
    // away, or a parent would have to agree to something untrue about a small child.
    const [askedFor, setAskedFor] = useState<string | null>(null);
    const declarationAsked =
        props.declaration !== null &&
        (askedFor === null || askedFor === draft.birth.text) &&
        Boolean(serverErrors.declaration ?? serverErrors.versions);
    const fieldErrors: PersonErrors = {
        ...Object.fromEntries(
            fields.map((field) => [
                field,
                clientErrors[field] ?? serverErrors[field],
            ]),
        ),
        ...(declarationAsked
            ? {
                  declaration:
                      clientErrors.declaration ??
                      (declared
                          ? undefined
                          : (serverErrors.declaration ??
                            serverErrors.versions)),
              }
            : {}),
    };
    const showsIdentity = person.nidMasked !== undefined;
    const links = [
        actions.vault
            ? { href: actions.vault, label: t('vault_pages.title') }
            : null,
        actions.sharing
            ? { href: actions.sharing, label: t('accounts.member.sharing') }
            : null,
        actions.consents
            ? { href: actions.consents, label: t('accounts.member.consents') }
            : null,
    ].filter((link) => link !== null);

    return (
        <AccountPage
            title={person.name}
            documentTitle={t('accounts.member.page_title')}
            back={{ href: actions.back, label: t('accounts.member.back') }}
            // Only while the viewer may change something for them: a reader acts for nobody.
            personName={actions.saveProfile ? person.name : null}
            problem={props.problem}
            dialog={dialog}
        >
            <AccountCard
                title={person.name}
                description={ageAndSex(person.age, person.sex)}
            >
                {membership ? (
                    <dl className="grid gap-3 sm:grid-cols-2">
                        <SummaryLine label={t('accounts.member.group')}>
                            {membership.groupName}
                        </SummaryLine>
                        <SummaryLine label={t('accounts.member.role')}>
                            <Badge
                                tone={
                                    membership.role === 'dependant'
                                        ? 'info'
                                        : 'neutral'
                                }
                            >
                                {t(`accounts.member.role_${membership.role}`)}
                            </Badge>
                        </SummaryLine>
                        {membership.relationship ? (
                            <SummaryLine label={t('accounts.member.relation')}>
                                {t(
                                    `accounts.relationship.${membership.relationship}`,
                                )}
                            </SummaryLine>
                        ) : null}
                        <SummaryLine label={t('accounts.member.joined')}>
                            <DateText value={membership.joinedAt} />
                        </SummaryLine>
                    </dl>
                ) : (
                    <p className="text-body text-text-secondary">
                        {t('accounts.member.cared_for')}
                    </p>
                )}
                {person.completenessPct !== undefined ? (
                    <CompletenessBar
                        pct={person.completenessPct}
                        missing={person.missingFields ?? []}
                    />
                ) : null}
            </AccountCard>

            {actions.ownAccount ? (
                <AccountCard
                    title={t('accounts.member.own_account_title', {
                        name: person.name,
                    })}
                    description={t('accounts.member.own_account_body')}
                >
                    <Link href={actions.ownAccount} className={linkClass}>
                        {t('accounts.member.own_account')}
                    </Link>
                </AccountCard>
            ) : null}

            <AccountCard title={t('accounts.profile.details')}>
                <PersonSummary
                    person={person}
                    areas={props.areas}
                    hide={fields}
                />
                {actions.saveProfile && fields.length > 0 ? (
                    <form
                        key={form.serial}
                        noValidate
                        className="flex flex-col gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();

                            const found = checkPersonDraft(t, draft, fields);

                            if (declarationAsked && !declared) {
                                found.declaration = t(
                                    'accounts.declaration.required',
                                );
                            }

                            setSaved(false);
                            setClientErrors(found);
                            setSubmits((count) => count + 1);

                            if (
                                Object.keys(found).length > 0 ||
                                !actions.saveProfile
                            ) {
                                return;
                            }

                            send(
                                {
                                    method: 'put',
                                    url: actions.saveProfile,
                                    data: {
                                        ...personPayload(draft, fields),
                                        version: form.version,
                                        ...(declarationAsked &&
                                        props.declaration
                                            ? {
                                                  declaration: true,
                                                  seen_by: props.seenBy.map(
                                                      (one) => one.id,
                                                  ),
                                                  versions: {
                                                      [props.declaration.key]:
                                                          props.declaration
                                                              .version,
                                                  },
                                                  shownLocale:
                                                      props.declaration.locale,
                                              }
                                            : {}),
                                    },
                                },
                                {
                                    // Saved: what came back is the new start.
                                    onSuccess: (page) => {
                                        const fresh =
                                            page.props as unknown as FamilyMemberPageProps;

                                        form.restart(
                                            fresh.person,
                                            fresh.areas,
                                            fresh.version,
                                        );
                                        clearTicks();
                                        setSaved(true);
                                    },
                                    onError: (errors) => {
                                        if (
                                            errors.declaration ??
                                            errors.versions
                                        ) {
                                            setAskedFor(draft.birth.text);
                                        }
                                    },
                                },
                            );
                        }}
                    >
                        <ErrorSummary
                            errors={fieldErrors}
                            focusKey={submits}
                            fieldIds={{
                                ...personFieldIds,
                                declaration: `consent-${props.declaration?.key}`,
                            }}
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
                        {declarationAsked && props.declaration ? (
                            <ConsentTextBlock
                                text={props.declaration}
                                label={t('accounts.declaration.label', {
                                    name: draft.name.trim() || person.name,
                                    brand: brand.name,
                                })}
                                checked={declared}
                                onCheckedChange={(checked) => {
                                    if (declaration) {
                                        setTick(declaration, checked);
                                    }
                                }}
                                error={fieldErrors.declaration}
                            >
                                <SeenBy
                                    name={draft.name.trim() || person.name}
                                    people={props.seenBy}
                                />
                            </ConsentTextBlock>
                        ) : null}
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

            {showsIdentity ? (
                <AccountCard
                    title={t('accounts.identity.title')}
                    description={t('accounts.identity.intro')}
                >
                    <IdentityCard
                        nidMasked={person.nidMasked ?? null}
                        address={person.address ?? null}
                        showUrl={actions.showNid}
                        saveUrl={actions.saveIdentity}
                        personName={person.name}
                        run={run}
                    />
                </AccountCard>
            ) : null}

            {person.allergies !== undefined ? (
                <AccountCard
                    title={t('accounts.health.allergy.title')}
                    description={t('accounts.health.allergy.intro')}
                >
                    <AllergyList
                        rows={person.allergies}
                        addUrl={actions.addAllergy}
                        run={run}
                        correctionHref={actions.corrections}
                    />
                </AccountCard>
            ) : null}

            {person.conditions !== undefined ? (
                <AccountCard
                    title={t('accounts.health.condition.title')}
                    description={t('accounts.health.condition.intro')}
                >
                    <ConditionList
                        rows={person.conditions}
                        addUrl={actions.addCondition}
                        run={run}
                        correctionHref={actions.corrections}
                    />
                </AccountCard>
            ) : null}

            {links.length > 0 ? (
                <AccountCard title={t('accounts.member.more')}>
                    <ul className="flex flex-col gap-1">
                        {links.map((link) => (
                            <li key={link.href}>
                                <Link href={link.href} className={linkClass}>
                                    {link.label}
                                </Link>
                            </li>
                        ))}
                    </ul>
                </AccountCard>
            ) : null}
        </AccountPage>
    );
}
