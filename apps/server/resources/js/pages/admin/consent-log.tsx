// AD-57 consent log (plan-WP-08 decision 28): every consent a person gave or withdrew, with the
// text version. A person is found by an exact phone number or a person id, sent with the reason
// only in the body of a POST (never in a URL); the fields are empty again after a search. An admin
// may search without a reason; operations must write one (10 to 300 characters), and until then
// the page shows neither the person nor a row. A search that finds nobody comes back through the
// shared `errors` in the one no-match sentence of AD-09. The rows are a server-paged table; the
// filters (the text, chosen from the keys that exist, and the days) live in the address of the
// result, which holds no phone.
import { usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useState } from 'react';
import { consentPlace, consentTextName } from '@/kit/accounts/consent-words';
import { PersonId } from '@/kit/accounts/person-id';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { SegmentedControl } from '@/kit/forms/segmented-control';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { ConsentLogPageProps, ConsentLogRow } from '@/types/admin-pages';

const answerTone = {
    given: 'success',
    withdrawn: 'warning',
    not_given: 'neutral',
} as const;

const REASON = { min: 10, max: 300 };

type By = 'phone' | 'person';

function strings(errors: Record<string, unknown>): Record<string, string> {
    return Object.fromEntries(
        Object.entries(errors)
            .filter(([, value]) => typeof value === 'string' && value !== '')
            .map(([key, value]) => [key, String(value)]),
    );
}

/** The search form. It is mounted again after every search, so nothing typed stays. */
function SearchForm({
    url,
    needsReason,
    run,
    onSent,
    onErrors,
}: {
    url: string;
    needsReason: boolean;
    run: RunAction;
    onSent: () => void;
    /** The words of the server about a search; null when a new search starts. */
    onErrors: (errors: Record<string, string> | null) => void;
}) {
    const { t } = useI18n();
    const [by, setBy] = useState<By>('phone');
    const [phone, setPhone] = useState<string | null>(null);
    const [personId, setPersonId] = useState('');
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const submit = () => {
        const next: Record<string, string> = {};
        const why = reason.trim();

        if (by === 'phone' && phone === null) {
            next.phone = t('accounts.admin.error.phone');
        }

        if (by === 'person' && personId.trim() === '') {
            next.person_id = t('accounts.admin.requests.open.error.person');
        }

        // A reason that is given must be a real one, whoever writes it.
        if ((needsReason || why !== '') && why.length < REASON.min) {
            next.reason = t('accounts.admin.error.reason_short', {
                min: REASON.min,
            });
        }

        setErrors(next);

        if (Object.keys(next).length > 0) {
            return;
        }

        onErrors(null);

        setBusy(true);
        run(
            {
                method: 'post',
                url,
                data: {
                    ...(by === 'phone'
                        ? { phone }
                        : { person_id: personId.trim() }),
                    ...(why === '' ? {} : { reason: why }),
                },
            },
            {
                onSuccess: onSent,
                // A search that the server answered is over, found or not: its words show beside
                // the form and the form starts empty again, so a typed number never stays.
                onError: (failed) => {
                    onErrors(strings(failed));
                    onSent();
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <form
            noValidate
            className="flex flex-col gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                submit();
            }}
        >
            <SegmentedControl<By>
                label={t('accounts.admin.log.by')}
                value={by}
                onChange={(next) => {
                    // The other field is taken away: nothing typed in it may stay behind unseen.
                    setBy(next);
                    setPhone(null);
                    setPersonId('');
                    setErrors({});
                }}
                options={[
                    { value: 'phone', label: t('accounts.admin.log.by.phone') },
                    {
                        value: 'person',
                        label: t('accounts.admin.log.by.person'),
                    },
                ]}
            />
            {by === 'phone' ? (
                <FormField
                    label={t('accounts.admin.lookup.phone')}
                    hint={t('accounts.admin.lookup.phone_hint')}
                    error={errors.phone}
                    required
                >
                    {(control) => (
                        <PhoneInput
                            {...control}
                            autoComplete="off"
                            onValueChange={(result) => setPhone(result.value)}
                        />
                    )}
                </FormField>
            ) : (
                <FormField
                    label={t('accounts.admin.requests.open.person')}
                    hint={t('accounts.admin.holds.person_hint')}
                    error={errors.person_id}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            autoComplete="off"
                            value={personId}
                            onChange={(event) =>
                                setPersonId(event.target.value)
                            }
                        />
                    )}
                </FormField>
            )}
            <FormField
                label={t('accounts.admin.reason_for_opening')}
                hint={t('accounts.admin.reason_for_opening.hint', {
                    min: REASON.min,
                })}
                error={errors.reason}
                required={needsReason}
                optional={!needsReason}
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={3}
                        maxLength={REASON.max}
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                    />
                )}
            </FormField>
            <Button
                type="submit"
                icon={Search}
                loading={busy}
                className="self-start"
            >
                {t('accounts.admin.log.find')}
            </Button>
        </form>
    );
}

export default function ConsentLog({
    textKeys,
    needsReason,
    person,
    records,
    actions,
}: ConsentLogPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { props } = usePage();
    const { run, dialog } = useAdminRun();
    const [formKey, setFormKey] = useState(0);
    const [sentErrors, setSentErrors] = useState<Record<string, string> | null>(
        null,
    );
    // What the server said about the last search: the answer of this visit, else the page's own.
    // `list` is the table's own error (a filter the server refused); the table shows that one.
    const shared = strings((props.errors ?? {}) as Record<string, unknown>);
    const problems = Object.entries(sentErrors ?? shared)
        .filter(([key, message]) => key !== 'list' && message !== '')
        .map(([, message]) => message);

    const columns: Column<ConsentLogRow>[] = [
        {
            key: 'consent',
            header: t('accounts.admin.log.column.consent'),
            priority: 1,
            cell: (row) => (
                <span className="flex flex-col">
                    {consentTextName(t, row.documentKey)}
                    {row.purpose ? (
                        <span className="text-small text-text-secondary">
                            {t(`accounts.admin.purpose.${row.purpose}`)}
                        </span>
                    ) : null}
                    <span className="text-small text-text-secondary">
                        {t('accounts.admin.log.version', {
                            n: row.version,
                            language: t(
                                `accounts.admin.text.lang.${row.locale}`,
                            ),
                        })}
                    </span>
                </span>
            ),
        },
        {
            key: 'status',
            header: t('accounts.admin.log.column.status'),
            priority: 2,
            cell: (row) => (
                <Badge tone={answerTone[row.action]}>
                    {t(`accounts.admin.log.action.${row.action}`)}
                </Badge>
            ),
        },
        {
            key: 'method',
            header: t('accounts.admin.log.column.method'),
            cell: (row) => (
                <span className="flex flex-col">
                    {/* Nobody gave it: no way it was given and no giver, only where and when it was asked. */}
                    {row.action === 'not_given'
                        ? null
                        : t(`accounts.admin.log.method.${row.method}`)}
                    <span className="text-small text-text-secondary">
                        {consentPlace(t, row.context)}
                    </span>
                </span>
            ),
        },
        {
            key: 'by',
            header: t('accounts.admin.log.column.by'),
            cell: (row) =>
                row.action === 'not_given'
                    ? t('admin_common.none')
                    : row.givenByName,
        },
        {
            key: 'when',
            header: t('accounts.admin.log.column.when'),
            priority: 3,
            cell: (row) => format.dateTime(row.recordedAt),
        },
    ];

    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'key',
            label: t('accounts.admin.log.filter.key'),
            options: textKeys.map((key) => ({
                value: key,
                label: consentTextName(t, key),
            })),
        },
        {
            kind: 'date',
            name: 'from',
            label: t('accounts.admin.log.filter.from'),
        },
        {
            kind: 'date',
            name: 'to',
            label: t('accounts.admin.log.filter.to'),
        },
    ];

    return (
        <AdminPage
            title={t('accounts.admin.log.title')}
            description={t('accounts.admin.log.description')}
            dialog={dialog}
        >
            <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,360px)_minmax(0,1fr)]">
                <AdminCard title={t('accounts.admin.log.form_title')}>
                    <SearchForm
                        key={formKey}
                        url={actions.search}
                        needsReason={needsReason}
                        run={run}
                        onSent={() => setFormKey((current) => current + 1)}
                        onErrors={setSentErrors}
                    />
                    <Alert tone="info" title={t('accounts.admin.logged.title')}>
                        {t('accounts.admin.logged.body')}
                    </Alert>
                </AdminCard>
                <div className="flex min-w-0 flex-col gap-6">
                    {problems.map((problem) => (
                        <Alert
                            key={problem}
                            tone="danger"
                            title={problem}
                            announce
                        />
                    ))}
                    {person !== null && records !== null ? (
                        <AdminCard title={person.name}>
                            <PersonId id={person.personId} name={person.name} />
                            <DataTable
                                prop="records"
                                data={records}
                                columns={columns}
                                filters={filters}
                                caption={t('accounts.admin.log.caption', {
                                    name: person.name,
                                })}
                                captionHidden
                                getRowId={(row) => row.id}
                                empty={{
                                    title: t('accounts.admin.log.empty.title'),
                                    message: t(
                                        'accounts.admin.log.empty.message',
                                    ),
                                }}
                            />
                        </AdminCard>
                    ) : (
                        <AdminCard>
                            <StateBlock
                                kind="empty"
                                icon={Search}
                                title={t('accounts.admin.log.start.title')}
                                message={
                                    needsReason
                                        ? t('accounts.admin.log.start.reason')
                                        : t('accounts.admin.log.start.message')
                                }
                            />
                        </AdminCard>
                    )}
                </div>
            </div>
        </AdminPage>
    );
}
