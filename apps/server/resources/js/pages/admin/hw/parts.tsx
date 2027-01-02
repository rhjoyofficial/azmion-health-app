// Parts of AD-64 and AD-66 (plan-WP-24 decision 27): a health worker registers the patient beside them. The worker types, the patient looks at
// it, ticks and reads the code out. The page never says whether the number has an account before that code was right.
import { SeenBy, besideNames } from '@/kit/accounts/seen-by';
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import {
    ConsentTextBlock,
    consentTextPayload,
    useConsentTicks,
} from '@/kit/accounts/consent-text';
import {
    PersonFields,
    checkPersonDraft,
    draftOfPerson,
    emptyPersonDraft,
    personPayload,
} from '@/kit/accounts/person-fields';
import type { PersonFieldKey } from '@/kit/accounts/person-fields';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { FormField } from '@/kit/forms/form-field';
import { errorWords } from '@/kit/forms/other-errors';
import { OtpInput } from '@/kit/forms/otp-input';
import { isoToDisplay } from '@/kit/forms/parse';
import { applyDigits } from '@/kit/i18n/format';
import { Select } from '@/kit/forms/select';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { Relationship } from '@/types/accounts-pages';
import type { HelpPageProps, TypedPerson } from '@/types/assist-pages';

export const CODE_LENGTH = 6;
export const wrap = 'h-auto max-w-full self-start py-2 whitespace-normal';

/** One write at a time, and its errors. */
export function useSending(run: RunAction) {
    const [busy, setBusy] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const send = (
        url: string,
        data: Record<string, unknown> = {},
        { key = url, onSuccess }: { key?: string; onSuccess?: () => void } = {},
    ) => {
        if (busy !== null) {
            return;
        }

        setBusy(key);
        setErrors({});
        run(
            { method: 'post', url, data },
            {
                onSuccess,
                onError: (failed) => setErrors(errorWords(failed)),
                onFinish: () => setBusy(null),
            },
        );
    };

    return { busy, errors, setErrors, send };
}

export type Sending = ReturnType<typeof useSending>;

const fields: PersonFieldKey[] = [
    'name',
    'birth_date',
    'sex',
    'upazila_id',
    'preferred_language',
];

/** The errors that this step shows at their own field; every other one stands above the card. */
export function fieldsShown(step: HelpPageProps['step'], typesIn: boolean) {
    return typesIn
        ? fields
        : {
              look: ['phone'],
              found: [],
              code: ['code'],
              pick: [],
              agree: ['code', 'signup_required'],
              family: ['relationship', 'declaration'],
          }[step];
}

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

/** Who the patient is, typed by the worker. */
export function PersonForm({
    form,
    person,
    url,
    sending,
    onSent,
}: {
    form: NonNullable<HelpPageProps['form']>;
    /** What was typed before; null for a new form. */
    person: TypedPerson | null;
    url: string;
    sending: Sending;
    onSent: () => void;
}) {
    const { t } = useI18n();
    const [draft, setDraft] = useState(() =>
        person === null
            ? emptyPersonDraft(form.languages)
            : draftOfPerson(person, form.areas),
    );
    const { busy, errors, setErrors, send } = sending;

    return (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                const found = errorWords(checkPersonDraft(t, draft, fields));

                if (Object.keys(found).length > 0) {
                    setErrors(found);

                    return;
                }

                send(url, personPayload(draft, fields), { onSuccess: onSent });
            }}
        >
            <p className="text-body text-text-secondary">
                {t('assist.register_text')}
            </p>
            <PersonFields
                draft={draft}
                onChange={setDraft}
                fields={fields}
                areas={form.areas}
                languages={form.languages}
                errors={errors}
                birthHint={t('assist.register_age', {
                    years: form.ownAccountAge,
                })}
            />
            <Button type="submit" className={wrap} loading={busy === url}>
                {t('assist.send_code')}
            </Button>
        </form>
    );
}

export function CodeField({
    code,
    onChange,
    error,
}: {
    code: string;
    onChange: (code: string) => void;
    error?: string;
}) {
    const { t } = useI18n();

    return (
        <FormField
            label={t('assist.code')}
            hint={t('assist.code_hint')}
            error={error}
            required
        >
            {(control) => (
                <OtpInput
                    {...control}
                    length={CODE_LENGTH}
                    autoComplete="off"
                    value={code}
                    onChange={onChange}
                />
            )}
        </FormField>
    );
}

/** What was typed, both texts with nothing ticked, and the code. */
export function Agree({
    register,
    minutes,
    url,
    resendUrl,
    sending,
    onChangePerson,
}: {
    register: NonNullable<HelpPageProps['register']>;
    minutes: number;
    url: string;
    resendUrl: string;
    sending: Sending;
    onChangePerson: () => void;
}) {
    const { t, digits } = useI18n();
    const [code, setCode] = useState('');
    const { person, documents } = register;
    const { ticks, setTick } = useConsentTicks(documents);
    const { busy, errors, setErrors, send } = sending;

    return (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                const found: Record<string, string> = {};

                for (const text of documents) {
                    if (text.required && ticks[text.key] !== true) {
                        found[text.key] = t('assist.tick_needed');
                    }
                }

                if (code.length < CODE_LENGTH) {
                    found.code = t('assist.code_short');
                }

                if (Object.keys(found).length > 0) {
                    setErrors(found);

                    return;
                }

                send(url, { code, ...consentTextPayload(documents, ticks) });
                setCode('');
            }}
        >
            <p role="status" className="text-body text-text-primary">
                {t('assist.code_sent', { m: minutes })}
            </p>
            <section className="flex flex-col gap-1">
                <p className="text-small text-text-secondary">
                    {t('assist.typed')}
                </p>
                <p className="text-body-strong wrap-anywhere text-text-primary">
                    {person.name}
                </p>
                <p className="text-body text-text-primary">
                    {applyDigits(isoToDisplay(person.birthDate), digits)},{' '}
                    {t(`accounts.person.sex_${person.sex}`)}
                </p>
                <Button
                    variant="ghost"
                    className={wrap}
                    onClick={onChangePerson}
                >
                    {t('assist.change')}
                </Button>
            </section>
            <p className="text-body text-text-secondary">
                {t('assist.agree_text')}
            </p>
            {documents.map((text) => (
                <ConsentTextBlock
                    key={text.key}
                    text={text}
                    checked={ticks[text.key] === true}
                    onCheckedChange={(checked) => setTick(text, checked)}
                    error={errors[text.key]}
                />
            ))}
            <CodeField code={code} onChange={setCode} error={errors.code} />
            <p className="text-small text-text-secondary">{t('assist.pin')}</p>
            <div className="flex flex-wrap gap-3">
                <Button type="submit" className={wrap} loading={busy === url}>
                    {t('assist.agree_submit')}
                </Button>
                <Button
                    variant="secondary"
                    loading={busy === resendUrl}
                    onClick={() => send(resendUrl)}
                >
                    {t('assist.send_again')}
                </Button>
            </div>
        </form>
    );
}

/** The number has an account: the person joins the family of its holder. */
export function JoinFamily({
    family,
    url,
    sending,
}: {
    family: NonNullable<HelpPageProps['family']>;
    url: string;
    sending: Sending;
}) {
    const { t } = useI18n();
    const { person, holder, seenBy } = family;
    const declaration =
        family.declaration && besideNames(family.declaration, seenBy);
    const [relationship, setRelationship] = useState('');
    const { ticks, setTick } = useConsentTicks(
        declaration === null ? [] : [declaration],
    );
    const { busy, errors, setErrors, send } = sending;
    const names = { name: person.name, holder };

    return (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                const found: Record<string, string> = {};

                if (relationship === '') {
                    found.relationship = t('assist.relation_needed');
                }

                if (declaration !== null && ticks[declaration.key] !== true) {
                    found.declaration = t('assist.declared_needed');
                }

                if (Object.keys(found).length > 0) {
                    setErrors(found);

                    return;
                }

                send(
                    url,
                    declaration === null
                        ? { relationship }
                        : {
                              relationship,
                              declaration: true,
                              seen_by: seenBy.map((one) => one.id),
                              versions: {
                                  [declaration.key]: declaration.version,
                              },
                          },
                );
            }}
        >
            <p className="text-body wrap-anywhere text-text-primary">
                {t('assist.family_text', names)}
            </p>
            <FormField
                label={t('assist.relation', names)}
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
            {declaration === null ? null : (
                <ConsentTextBlock
                    text={declaration}
                    label={t('assist.declared', names)}
                    checked={ticks[declaration.key] === true}
                    onCheckedChange={(checked) => setTick(declaration, checked)}
                    error={errors.declaration}
                >
                    <SeenBy name={person.name} people={seenBy} />
                </ConsentTextBlock>
            )}
            <Button type="submit" className={wrap} loading={busy === url}>
                {t('assist.family_submit')}
            </Button>
        </form>
    );
}

const linkLook =
    'inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4';

/** The own sessions that are over: a day, how it ended and first letters. */
export function EndedSessions({ ended }: { ended: HelpPageProps['ended'] }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <AdminCard title={t('assist.ended')}>
            {ended.rows.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('assist.ended.none')}
                </p>
            ) : (
                <ul className="flex flex-col divide-y divide-border-default">
                    {ended.rows.map((one) => (
                        <li key={one.id} className="py-3">
                            <p className="text-body-strong text-text-primary">
                                {one.initials ?? t('assist.ended.unknown')}
                            </p>
                            <p className="text-small text-text-secondary">
                                {format.date(one.startedAt)}.{' '}
                                {t(`assist.how.${one.how}`)}
                            </p>
                        </li>
                    ))}
                </ul>
            )}
            {ended.newerUrl === null && ended.olderUrl === null ? null : (
                <div className="flex flex-wrap gap-4">
                    {ended.newerUrl === null ? null : (
                        <Link href={ended.newerUrl} className={linkLook}>
                            {t('assist.newer')}
                        </Link>
                    )}
                    {ended.olderUrl === null ? null : (
                        <Link href={ended.olderUrl} className={linkLook}>
                            {t('assist.older')}
                        </Link>
                    )}
                </div>
            )}
        </AdminCard>
    );
}
