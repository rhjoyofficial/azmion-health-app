// AD-36 one version of a consent text, both languages (plan-WP-08 decision 25). A draft is edited
// per language (title, text) with the purposes of the version; a purpose the key already had is
// ticked and locked (a version may add a purpose, never drop one). Every save takes a reason.
// Publishing needs both languages filled and saved, says in plain words who is asked again and
// what is retired before its button works, takes a reason and goes through the step-up.
// A published or retired version is read-only. The page prop `key` never reaches a React
// component (React keeps `key` for itself), so it is read from the page object.
import { usePage } from '@inertiajs/react';
import { Send } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    ConsentPurposeCode,
    ConsentTextEditPageProps,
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

type Pending = { kind: 'save'; language: Language } | { kind: 'publish' };

export default function ConsentTextEdit({
    version,
    status,
    audience,
    signupTick,
    required,
    purposes,
    lockedPurposes,
    texts,
    actions,
}: Omit<ConsentTextEditPageProps, 'key'>) {
    const { t } = useI18n();
    const { props } = usePage();
    const { run, dialog } = useAdminRun();
    const textKey = String((props as { key?: unknown }).key ?? '');
    const [typed, setTyped] = useState({
        en: { title: texts.en.title, body: texts.en.body },
        bn: { title: texts.bn.title, body: texts.bn.body },
    });
    const [chosen, setChosen] = useState<ConsentPurposeCode[]>(purposes);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failure, setFailure] = useState<string | null>(null);
    const [pending, setPending] = useState<Pending | null>(null);
    const [busy, setBusy] = useState(false);
    const editable = texts.en.updateUrl !== null || texts.bn.updateUrl !== null;
    const purposeList = PURPOSES.filter(
        (purpose) =>
            lockedPurposes.includes(purpose) || chosen.includes(purpose),
    );
    const purposesChanged =
        purposeList.length !== purposes.length ||
        purposeList.some((purpose) => !purposes.includes(purpose));
    const changed = (language: Language) =>
        typed[language].title !== texts[language].title ||
        typed[language].body !== texts[language].body;
    const unsaved = editable && (changed('en') || changed('bn') || purposesChanged);
    const incomplete = LANGUAGES.some(
        (language) =>
            texts[language].title.trim() === '' ||
            texts[language].body.trim() === '',
    );

    const set = (language: Language, field: 'title' | 'body', value: string) =>
        setTyped((current) => ({
            ...current,
            [language]: { ...current[language], [field]: value },
        }));

    const startSave = (language: Language) => {
        if (
            typed[language].title.trim() === '' ||
            typed[language].body.trim() === ''
        ) {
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

        setBusy(true);
        setFailure(null);
        run(
            pending.kind === 'publish'
                ? { method: 'post', url, data: { reason: reason ?? '' } }
                : {
                      method: 'put',
                      url,
                      data: {
                          title: typed[pending.language].title.trim(),
                          body: typed[pending.language].body,
                          purposes: purposeList,
                          reason: reason ?? '',
                      },
                  },
            {
                onSuccess: () => setPending(null),
                onDeferred: () => setPending(null),
                onError: (failed) => {
                    setPending(null);
                    setFailure(
                        String(
                            Object.values(failed)[0] ??
                                t('accounts.admin.error.not_done'),
                        ),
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
            title={t('accounts.admin.text.title', { key: textKey, n: version })}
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
            {failure ? <Alert tone="danger" title={failure} announce /> : null}
            {status === 'draft' && (incomplete || actions.publish === null) ? (
                <Alert
                    tone="warning"
                    title={t('accounts.admin.text.both_required')}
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
                                            locked || chosen.includes(purpose)
                                        }
                                        disabled={locked}
                                        onCheckedChange={(checked) =>
                                            setChosen((current) =>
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
                                <div lang={language} className="flex flex-col gap-2">
                                    <h3 className="text-body-strong text-text-primary">
                                        {text.title}
                                    </h3>
                                    <p className="text-body whitespace-pre-wrap text-text-primary">
                                        {text.body}
                                    </p>
                                </div>
                            ) : (
                                <>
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
                                                value={typed[language].title}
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
                                                value={typed[language].body}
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
                              key: textKey,
                              n: version,
                          })
                        : t('accounts.admin.text.save.title')
                }
                description={
                    pending?.kind === 'publish'
                        ? signupTick !== null && audience === 'patient'
                            ? t('accounts.admin.text.publish.body.signup')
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
