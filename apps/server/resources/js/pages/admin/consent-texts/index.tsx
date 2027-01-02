// AD-36 consent texts (plan-WP-08 decision 25): every key of every audience with its versions,
// newest first, and "new draft version": a pair of drafts in bn and en that starts from one title
// and text. What a key is for (audience, sign-up tick, required) never changes with a version, and
// its purposes may gain a value but never lose one, so the purposes a key already has are ticked
// and locked in the form. Nothing here publishes: that is on the version's own page.
import { Link } from '@inertiajs/react';
import { FilePlus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { StateBlock } from '@/kit/feedback/state-block';
import { Sheet } from '@/kit/feedback/sheet';
import { Checkbox } from '@/kit/forms/checkbox';
import { consentTextName } from '@/kit/accounts/consent-words';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { OtherErrors, errorWords } from '@/kit/forms/other-errors';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    ConsentPurposeCode,
    ConsentTextKeyRow,
    ConsentTextVersionRow,
    ConsentTextsPageProps,
} from '@/types/admin-pages';

const CONSENT_PURPOSES: ConsentPurposeCode[] = [
    'terms',
    'privacy',
    'recording',
    'ai_listening',
    'improvement',
    'offers',
    'consult',
    'sharing',
    'consult_form',
];

const CONSENT_BODY_MAX = 50000;
const TITLE_MAX = 200;
const REASON_MAX = 300;

const versionTone: Record<ConsentTextVersionRow['status'], BadgeTone> = {
    draft: 'warning',
    published: 'success',
    retired: 'neutral',
};

type DraftForm = {
    title: string;
    body: string;
    purposes: ConsentPurposeCode[];
    reason: string;
};

export default function ConsentTexts({ keys, actions }: ConsentTextsPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [target, setTarget] = useState<ConsentTextKeyRow | null>(null);
    const [form, setForm] = useState<DraftForm>({
        title: '',
        body: '',
        purposes: [],
        reason: '',
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const start = (row: ConsentTextKeyRow) => {
        setTarget(row);
        setForm({ title: '', body: '', purposes: row.purposes, reason: '' });
        setErrors({});
    };

    const togglePurpose = (purpose: ConsentPurposeCode, on: boolean) =>
        setForm((current) => ({
            ...current,
            purposes: on
                ? [...current.purposes.filter((p) => p !== purpose), purpose]
                : current.purposes.filter((p) => p !== purpose),
        }));

    const submit = () => {
        // Enter in the title while the first one is on its way.
        if (target === null || busy) {
            return;
        }

        const next: Record<string, string> = {};

        if (form.title.trim() === '') {
            next.title = t('accounts.admin.texts.error.title');
        }

        if (form.body.trim() === '') {
            next.body = t('accounts.admin.texts.error.body');
        }

        if (form.reason.trim() === '') {
            next.reason = t('accounts.admin.texts.error.reason');
        }

        setErrors(next);

        if (Object.keys(next).length > 0) {
            return;
        }

        setBusy(true);
        run(
            {
                method: 'post',
                url: actions.create,
                data: {
                    key: target.key,
                    // In the fixed order of the list, whatever order they were ticked in.
                    purposes: CONSENT_PURPOSES.filter((purpose) =>
                        form.purposes.includes(purpose),
                    ),
                    title: form.title.trim(),
                    body: form.body,
                    reason: form.reason.trim(),
                },
            },
            {
                onSuccess: () => setTarget(null),
                onError: (failed) => setErrors(errorWords(failed)),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <AdminPage
            title={t('accounts.admin.texts.title')}
            description={t('accounts.admin.texts.description')}
            dialog={dialog}
        >
            {keys.length === 0 ? (
                <AdminCard>
                    <StateBlock
                        kind="empty"
                        title={t('accounts.admin.texts.empty.title')}
                        message={t('accounts.admin.texts.empty.message')}
                    />
                </AdminCard>
            ) : null}
            {keys.map((row) => {
                const hasDraft = row.versions.some(
                    (version) => version.status === 'draft',
                );

                return (
                    <AdminCard
                        key={row.key}
                        title={consentTextName(t, row.key)}
                        actions={
                            hasDraft ? undefined : (
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    icon={FilePlus}
                                    onClick={() => start(row)}
                                    aria-label={t(
                                        'accounts.admin.texts.new_draft_of',
                                        { key: consentTextName(t, row.key) },
                                    )}
                                >
                                    {t('accounts.admin.texts.new_draft')}
                                </Button>
                            )
                        }
                    >
                        <div className="flex flex-wrap items-center gap-2">
                            <Badge tone="primary">
                                {t(
                                    `accounts.admin.texts.audience.${row.audience}`,
                                )}
                            </Badge>
                            {row.signupTick === null ? null : (
                                <Badge tone="info">
                                    {t('accounts.admin.texts.signup_tick', {
                                        n: row.signupTick,
                                    })}
                                </Badge>
                            )}
                            <Badge tone="neutral">
                                {row.required
                                    ? t('accounts.admin.texts.required')
                                    : t('accounts.admin.texts.optional')}
                            </Badge>
                        </div>
                        <p className="text-body text-text-secondary">
                            {t('accounts.admin.texts.purposes_line', {
                                list: row.purposes
                                    .map((purpose) =>
                                        t(`accounts.admin.purpose.${purpose}`),
                                    )
                                    .join(', '),
                            })}
                        </p>
                        <ul className="flex flex-col divide-y divide-border-default rounded-md border border-border-default">
                            {row.versions.map((version) => (
                                <li
                                    key={version.version}
                                    className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2 text-body"
                                >
                                    <Link
                                        href={version.url}
                                        className="text-body-strong text-text-link underline-offset-4 hover:underline"
                                        aria-label={t(
                                            'accounts.admin.texts.version_of',
                                            {
                                                key: consentTextName(
                                                    t,
                                                    row.key,
                                                ),
                                                n: version.version,
                                            },
                                        )}
                                    >
                                        {t('admin_common.version', {
                                            n: version.version,
                                        })}
                                    </Link>
                                    <Badge tone={versionTone[version.status]}>
                                        {t(
                                            `accounts.admin.texts.status.${version.status}`,
                                        )}
                                    </Badge>
                                    {version.publishedAt ? (
                                        <span className="ml-auto text-small text-text-secondary">
                                            {t(
                                                'accounts.admin.texts.published_at',
                                                {
                                                    when: format.dateTime(
                                                        version.publishedAt,
                                                    ),
                                                },
                                            )}
                                        </span>
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                    </AdminCard>
                );
            })}
            <Sheet
                open={target !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setTarget(null);
                    }
                }}
                title={t('accounts.admin.texts.new_draft_of', {
                    key: consentTextName(t, target?.key ?? ''),
                })}
                description={t('accounts.admin.texts.new_draft.description')}
                footer={
                    <Button loading={busy} onClick={submit}>
                        {t('accounts.admin.texts.new_draft.submit')}
                    </Button>
                }
            >
                <form
                    noValidate
                    className="flex flex-col gap-4 px-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        submit();
                    }}
                >
                    <OtherErrors
                        errors={errors}
                        fields={['title', 'body', 'purposes', 'reason']}
                    />
                    <FormField
                        label={t('accounts.admin.texts.field.title')}
                        error={errors.title}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={TITLE_MAX}
                                value={form.title}
                                onChange={(event) =>
                                    setForm((current) => ({
                                        ...current,
                                        title: event.target.value,
                                    }))
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('accounts.admin.texts.field.body')}
                        error={errors.body}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={8}
                                maxLength={CONSENT_BODY_MAX}
                                value={form.body}
                                onChange={(event) =>
                                    setForm((current) => ({
                                        ...current,
                                        body: event.target.value,
                                    }))
                                }
                            />
                        )}
                    </FormField>
                    <fieldset className="flex flex-col gap-2">
                        <legend className="text-label text-text-primary">
                            {t('accounts.admin.texts.field.purposes')}
                        </legend>
                        <p className="text-caption-regular text-text-secondary">
                            {t('accounts.admin.texts.purposes_locked')}
                        </p>
                        {CONSENT_PURPOSES.map((purpose) => {
                            const locked =
                                target?.purposes.includes(purpose) ?? false;

                            return (
                                <Checkbox
                                    key={purpose}
                                    label={t(
                                        `accounts.admin.purpose.${purpose}`,
                                    )}
                                    checked={
                                        locked ||
                                        form.purposes.includes(purpose)
                                    }
                                    disabled={locked}
                                    onCheckedChange={(checked) =>
                                        togglePurpose(purpose, checked === true)
                                    }
                                />
                            );
                        })}
                        <FieldError>{errors.purposes}</FieldError>
                    </fieldset>
                    <FormField
                        label={t('admin_common.reason.label')}
                        hint={t('admin_common.reason.hint')}
                        error={errors.reason}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={2}
                                maxLength={REASON_MAX}
                                value={form.reason}
                                onChange={(event) =>
                                    setForm((current) => ({
                                        ...current,
                                        reason: event.target.value,
                                    }))
                                }
                            />
                        )}
                    </FormField>
                </form>
            </Sheet>
        </AdminPage>
    );
}
