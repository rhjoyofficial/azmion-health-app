// AD-36 one version of a consent text, both languages (plan-WP-08 decision 25). A draft is edited
// per language (title, text) with the purposes of the version; a purpose the key already had is
// ticked and locked (a version may add a purpose, never drop one). Every save takes a reason.
// Publishing needs both languages filled and saved, says in plain words who is asked again and
// what is retired before its button works, takes a reason and goes through the step-up.
// A published or retired version is read-only.
//
// Every language carries the version of its row, and a save sends the version its words were typed
// on; a publish sends `draftVersion`, the version of the two drafts on the screen. A save keeps the
// page, also after a stale answer (a legal text can be long to type again): the typed words stay,
// the page says that someone else saved, and that language is not saved until the fresh words are
// loaded (kit/data/versioned-form). The purposes belong to both rows and have no version of their
// own, so what the server holds stands in for it.
import { usePage } from '@inertiajs/react';
import { Send } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { ChangedElsewhere, useVersionedForm } from '@/kit/data/versioned-form';
import type { Versioned } from '@/kit/data/versioned-form';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Checkbox } from '@/kit/forms/checkbox';
import { consentTextName } from '@/kit/accounts/consent-words';
import { FormField } from '@/kit/forms/form-field';
import { OtherErrors, errorWords } from '@/kit/forms/other-errors';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    ConsentPurposeCode,
    ConsentTextEditPageProps,
    ConsentTextLanguage,
} from '@/types/admin-pages';

const PURPOSES: ConsentPurposeCode[] = [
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

const BODY_MAX = 50000;
const TITLE_MAX = 200;
const REASON = { minLength: 1, maxLength: 300 };

type Language = 'en' | 'bn';

const LANGUAGES: Language[] = ['en', 'bn'];

const statusTone: Record<ConsentTextEditPageProps['status'], BadgeTone> = {
    draft: 'warning',
    published: 'success',
    retired: 'neutral',
};

type Words = { title: string; body: string };

function wordsOf({
    title,
    body,
    version,
}: ConsentTextLanguage): Versioned<Words> {
    return { version, values: { title, body } };
}

const sameWords = (a: Words, b: Words) =>
    a.title.trim() === b.title.trim() && a.body.trim() === b.body.trim();

/** In the fixed order of the list, so that two sets can be compared. */
const inOrder = (purposes: ConsentPurposeCode[]) =>
    PURPOSES.filter((purpose) => purposes.includes(purpose));

function purposesOf(
    purposes: ConsentPurposeCode[],
): Versioned<ConsentPurposeCode[]> {
    const values = inOrder(purposes);

    return { version: values.join(' '), values };
}

const samePurposes = (a: ConsentPurposeCode[], b: ConsentPurposeCode[]) =>
    inOrder(a).join(' ') === inOrder(b).join(' ');

type Pending = { kind: 'save'; language: Language } | { kind: 'publish' };

export default function ConsentTextEdit({
    textKey,
    version,
    draftVersion,
    status,
    audience,
    signupTick,
    required,
    purposes,
    lockedPurposes,
    texts,
    actions,
}: ConsentTextEditPageProps) {
    const { t } = useI18n();
    const { props } = usePage();
    const { run, dialog } = useAdminRun();
    const stale = (props.errors as Record<string, string> | undefined)
        ?.stale_write;
    const forms = {
        en: useVersionedForm(wordsOf(texts.en), sameWords),
        bn: useVersionedForm(wordsOf(texts.bn), sameWords),
    };
    const chosen = useVersionedForm(purposesOf(purposes), samePurposes);
    const [errors, setErrors] = useState<Record<string, string>>({});
    // What the server refused about the last save or publish.
    const [refused, setRefused] = useState<Record<string, string>>({});
    const [pending, setPending] = useState<Pending | null>(null);
    const [busy, setBusy] = useState(false);
    const editable = texts.en.updateUrl !== null || texts.bn.updateUrl !== null;
    const purposeList = inOrder([...lockedPurposes, ...chosen.typed]);
    const unsaved =
        editable && (forms.en.touched || forms.bn.touched || chosen.touched);
    const incomplete = LANGUAGES.some(
        (language) =>
            texts[language].title.trim() === '' ||
            texts[language].body.trim() === '',
    );

    const set = (language: Language, field: 'title' | 'body', value: string) =>
        forms[language].setTyped((current) => ({
            ...current,
            [field]: value,
        }));

    const startSave = (language: Language) => {
        const words = forms[language].typed;

        if (words.title.trim() === '' || words.body.trim() === '') {
            setErrors({ [language]: t('accounts.admin.text.error.empty') });

            return;
        }

        setErrors({});
        setPending({ kind: 'save', language });
    };

    const confirm = (reason?: string) => {
        if (pending === null) {
            return;
        }

        const url =
            pending.kind === 'publish'
                ? actions.publish
                : texts[pending.language].updateUrl;

        if (url === null) {
            return;
        }

        const saving = pending.kind === 'save' ? pending.language : null;

        setBusy(true);
        setRefused({});
        run(
            pending.kind === 'publish'
                ? {
                      method: 'post',
                      url,
                      data: { reason: reason ?? '', version: draftVersion },
                  }
                : {
                      method: 'put',
                      url,
                      data: {
                          title: forms[pending.language].typed.title.trim(),
                          body: forms[pending.language].typed.body,
                          purposes: purposeList,
                          reason: reason ?? '',
                          // The version these words were typed on, never a newer one.
                          version: forms[pending.language].version,
                      },
                  },
            {
                // Every field of this page lives in a versioned form: keep the typing.
                ...(saving === null ? {} : { preserveState: true }),
                onSuccess: (page) => {
                    setPending(null);

                    if (saving !== null) {
                        // Go on from what the server stored.
                        const stored =
                            page.props as unknown as ConsentTextEditPageProps;

                        forms[saving].saved(
                            wordsOf(stored.texts[saving]),
                            forms[saving].typed,
                        );
                        chosen.saved(purposesOf(stored.purposes), chosen.typed);
                    }
                },
                onDeferred: () => setPending(null),
                onError: (failed) => {
                    setPending(null);
                    setRefused(
                        Object.keys(failed).length > 0
                            ? errorWords(failed)
                            : { form: t('accounts.admin.error.not_done') },
                    );
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const languageName = (language: Language) =>
        t(`accounts.admin.text.lang.${language}`);

    return (
        <AdminPage
            title={t('accounts.admin.text.title', {
                key: consentTextName(t, textKey),
                n: version,
            })}
            description={t(`accounts.admin.text.description.${status}`)}
            back={{ href: actions.back, label: t('admin_common.back') }}
            actions={
                actions.publish ? (
                    <Button
                        icon={Send}
                        disabled={unsaved}
                        onClick={() => setPending({ kind: 'publish' })}
                    >
                        {t('accounts.admin.text.publish', { n: version })}
                    </Button>
                ) : undefined
            }
            dialog={dialog}
        >
            {stale ? <Alert tone="danger" title={stale} announce /> : null}
            <OtherErrors errors={refused} fields={[]} />
            {status === 'draft' && (incomplete || actions.publish === null) ? (
                <Alert
                    tone="warning"
                    title={
                        incomplete
                            ? t('accounts.admin.text.both_required')
                            : t('accounts.admin.text.each_its_own')
                    }
                />
            ) : null}
            {actions.publish && unsaved ? (
                <Alert tone="info" title={t('accounts.admin.text.unsaved')} />
            ) : null}
            <AdminCard
                title={t('accounts.admin.text.about')}
                actions={
                    <Badge tone={statusTone[status]}>
                        {t(`accounts.admin.texts.status.${status}`)}
                    </Badge>
                }
            >
                <div className="flex flex-wrap items-center gap-2">
                    <Badge tone="primary">
                        {t(`accounts.admin.texts.audience.${audience}`)}
                    </Badge>
                    {signupTick === null ? null : (
                        <Badge tone="info">
                            {t('accounts.admin.texts.signup_tick', {
                                n: signupTick,
                            })}
                        </Badge>
                    )}
                    <Badge tone="neutral">
                        {required
                            ? t('accounts.admin.texts.required')
                            : t('accounts.admin.texts.optional')}
                    </Badge>
                </div>
                {editable ? (
                    <fieldset className="flex flex-col gap-2">
                        <legend className="text-label text-text-primary">
                            {t('accounts.admin.texts.field.purposes')}
                        </legend>
                        <p className="text-caption-regular text-text-secondary">
                            {t('accounts.admin.texts.purposes_locked')}
                        </p>
                        {chosen.outdated ? (
                            <ChangedElsewhere onReload={chosen.refill} />
                        ) : null}
                        <div className="grid gap-2 sm:grid-cols-2">
                            {PURPOSES.map((purpose) => {
                                const locked = lockedPurposes.includes(purpose);

                                return (
                                    <Checkbox
                                        key={purpose}
                                        label={t(
                                            `accounts.admin.purpose.${purpose}`,
                                        )}
                                        checked={
                                            locked ||
                                            chosen.typed.includes(purpose)
                                        }
                                        disabled={locked}
                                        onCheckedChange={(checked) =>
                                            chosen.setTyped((current) =>
                                                checked === true
                                                    ? [
                                                          ...current.filter(
                                                              (p) =>
                                                                  p !== purpose,
                                                          ),
                                                          purpose,
                                                      ]
                                                    : current.filter(
                                                          (p) => p !== purpose,
                                                      ),
                                            )
                                        }
                                    />
                                );
                            })}
                        </div>
                    </fieldset>
                ) : (
                    <p className="text-body text-text-secondary">
                        {t('accounts.admin.texts.purposes_line', {
                            list: purposes
                                .map((purpose) =>
                                    t(`accounts.admin.purpose.${purpose}`),
                                )
                                .join(', '),
                        })}
                    </p>
                )}
            </AdminCard>
            <div className="grid items-start gap-6 lg:grid-cols-2">
                {LANGUAGES.map((language) => {
                    const text = texts[language];
                    const heading = t('accounts.admin.text.card', {
                        language: languageName(language),
                        n: version,
                    });

                    return (
                        <AdminCard
                            key={language}
                            title={heading}
                            actions={
                                <Badge tone={statusTone[status]}>
                                    {t(`accounts.admin.texts.status.${status}`)}
                                </Badge>
                            }
                        >
                            {text.updateUrl === null ? (
                                <div className="flex flex-col gap-2">
                                    <h3
                                        lang={language}
                                        className="text-body-strong text-text-primary"
                                    >
                                        {text.title}
                                    </h3>
                                    <p
                                        lang={language}
                                        className="text-body whitespace-pre-wrap text-text-primary"
                                    >
                                        {text.body}
                                    </p>
                                </div>
                            ) : (
                                <>
                                    {forms[language].outdated ? (
                                        <ChangedElsewhere
                                            onReload={forms[language].refill}
                                        />
                                    ) : null}
                                    <FormField
                                        label={t(
                                            'accounts.admin.texts.field.title',
                                        )}
                                        required
                                    >
                                        {(control) => (
                                            <TextInput
                                                {...control}
                                                lang={language}
                                                maxLength={TITLE_MAX}
                                                value={
                                                    forms[language].typed.title
                                                }
                                                onChange={(event) =>
                                                    set(
                                                        language,
                                                        'title',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t(
                                            'accounts.admin.texts.field.body',
                                        )}
                                        error={errors[language]}
                                        required
                                    >
                                        {(control) => (
                                            <Textarea
                                                {...control}
                                                lang={language}
                                                rows={14}
                                                maxLength={BODY_MAX}
                                                value={
                                                    forms[language].typed.body
                                                }
                                                onChange={(event) =>
                                                    set(
                                                        language,
                                                        'body',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        )}
                                    </FormField>
                                    <Button
                                        variant="secondary"
                                        className="self-start"
                                        disabled={
                                            forms[language].outdated ||
                                            chosen.outdated
                                        }
                                        onClick={() => startSave(language)}
                                    >
                                        {t(
                                            `accounts.admin.text.save.${language}`,
                                        )}
                                    </Button>
                                </>
                            )}
                        </AdminCard>
                    );
                })}
            </div>
            <ConfirmDialog
                open={pending !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPending(null);
                    }
                }}
                tone={pending?.kind === 'publish' ? 'danger' : 'confirm'}
                title={
                    pending?.kind === 'publish'
                        ? t('accounts.admin.text.publish.title', {
                              key: consentTextName(t, textKey),
                              n: version,
                          })
                        : t('accounts.admin.text.save.title')
                }
                description={
                    pending?.kind === 'publish'
                        ? signupTick !== null && audience === 'patient'
                            ? t(
                                  required
                                      ? 'accounts.admin.text.publish.body.signup'
                                      : 'accounts.admin.text.publish.body.signup_optional',
                              )
                            : t('accounts.admin.text.publish.body.other')
                        : t('accounts.admin.text.save.body')
                }
                confirmLabel={
                    pending?.kind === 'publish'
                        ? t('accounts.admin.text.publish', { n: version })
                        : pending?.kind === 'save'
                          ? t(`accounts.admin.text.save.${pending.language}`)
                          : t('admin_common.save_change')
                }
                reasonRequired={{
                    ...REASON,
                    label: t('admin_common.reason.label'),
                }}
                busy={busy}
                onConfirm={confirm}
            />
        </AdminPage>
    );
}
