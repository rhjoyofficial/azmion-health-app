// Small parts the doctor's own pages share (plan-WP-11 group A: DC-02, DC-03, DC-26, the consent and
// the own profile): a card with a heading, the banner about a new consent text, the languages, the
// two bio texts.
import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { isExpired } from '@/kit/data/stale-write';
import { Banner } from '@/kit/feedback/banner';
import { Checkbox } from '@/kit/forms/checkbox';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import type { Bilingual } from '@/types/doctors-pages';

/** The name of something in the language of the page. */
export function useName(): (name: Bilingual) => string {
    const { locale } = useI18n();

    return (name) => (locale === 'bn' ? name.bn : name.en);
}

/** A card with its own heading; `focusKey` moves the focus to the heading when it changes. */
export function OwnCard({
    title,
    description,
    children,
    focusKey,
}: {
    title: string;
    description?: ReactNode;
    children: ReactNode;
    focusKey?: number;
}) {
    const heading = useRef<HTMLHeadingElement>(null);
    const seen = useRef(focusKey);

    useEffect(() => {
        if (seen.current !== focusKey) {
            seen.current = focusKey;
            heading.current?.focus();
        }
    }, [focusKey]);

    return (
        <section
            aria-label={title}
            className="flex w-full max-w-2xl flex-col gap-5 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4"
        >
            <div className="flex flex-col gap-1">
                <h2
                    ref={heading}
                    tabIndex={-1}
                    className="text-h2 text-text-primary outline-none"
                >
                    {title}
                </h2>
                {description ? (
                    <p className="text-body text-text-secondary">
                        {description}
                    </p>
                ) : null}
            </div>
            {children}
        </section>
    );
}

export function ConsentDueBanner({ url }: { url: string | null }) {
    const { t } = useI18n();

    return url === null ? null : (
        <Banner
            kind="info"
            title={t('doctors.consent.due_title')}
            message={t('doctors.consent.due_message')}
            action={{
                label: t('doctors.consent.due_action'),
                onClick: () => router.visit(url),
            }}
        />
    );
}

/** 1 to 5 languages of the list the server sent; the server checks them again. */
export function LanguageChoice({
    choices,
    value,
    onChange,
    error,
}: {
    choices: string[];
    value: string[];
    onChange: (value: string[]) => void;
    error?: string;
}) {
    const { t } = useI18n();

    return (
        <fieldset
            id="languages"
            tabIndex={-1}
            aria-describedby={error ? 'languages-error' : undefined}
            className="flex flex-col gap-1.5 outline-none"
        >
            <legend className="text-label text-text-primary">
                {t('doctors.profile.languages', { min: 1, max: 5 })}
            </legend>
            <div className="flex flex-wrap gap-x-6">
                {choices.map((code) => (
                    <Checkbox
                        key={code}
                        label={t(`doctors.language.${code}`)}
                        checked={value.includes(code)}
                        onCheckedChange={(checked) =>
                            onChange(
                                choices.filter((one) =>
                                    one === code
                                        ? checked === true
                                        : value.includes(one),
                                ),
                            )
                        }
                    />
                ))}
            </div>
            <FieldError id="languages-error">{error}</FieldError>
        </fieldset>
    );
}

export type Bios = { bn: string; en: string };

export function BioFields({
    value,
    onChange,
    maxChars,
    errors,
}: {
    value: Bios;
    onChange: (value: Bios) => void;
    maxChars: number;
    errors: Record<string, string | undefined>;
}) {
    const { t } = useI18n();

    return (
        <>
            {(['bn', 'en'] as const).map((locale) => (
                <FormField
                    key={locale}
                    id={`bio_${locale}`}
                    label={t(`doctors.profile.bio_${locale}`)}
                    hint={t('doctors.profile.bio_hint')}
                    error={errors[`bio_${locale}`]}
                    optional
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            lang={locale}
                            maxLength={maxChars}
                            value={value[locale]}
                            onChange={(event) =>
                                onChange({
                                    ...value,
                                    [locale]: event.target.value,
                                })
                            }
                        />
                    )}
                </FormField>
            ))}
        </>
    );
}

/**
 * Sends one form of an own page and keeps its state: busy, a counter for the error summary, and
 * whether the errors on the page came from THIS form (a page holds several).
 */
export function useOwnForm() {
    const { t } = useI18n();
    const { component } = usePage();
    const [busy, setBusy] = useState(false);
    const [submits, setSubmits] = useState(0);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const send = (
        method: 'post' | 'put',
        url: string,
        data: Parameters<typeof router.post>[1],
        options: {
            headers?: Record<string, string>;
            onSaved?: () => void;
            /** The server has answered, yes or no; not called when nobody knows. */
            onAnswer?: () => void;
        } = {},
    ) => {
        let isReplayed = false;

        setSubmits((count) => count + 1);
        router[method](url, data, {
            preserveScroll: true,
            preserveState: true,
            headers: options.headers,
            onStart: () => setBusy(true),
            onSuccess: () => {
                setErrors({});
                options.onAnswer?.();
                options.onSaved?.();
            },
            onError: (found) => {
                setErrors(found);

                // The page was open too long: an earlier try is as unknown as it was.
                if (!isExpired(found)) {
                    options.onAnswer?.();
                }
            },
            // The first try had arrived: its kept answer comes back empty, so the page is opened anew. The
            // same when the server knows the key with other words.
            onHttpException: ({ headers, data: answer }) => {
                const { code } = (
                    typeof answer === 'object' && answer !== null ? answer : {}
                ) as { code?: unknown };
                isReplayed =
                    code === 'idempotency_key_reused' ||
                    Object.keys(headers).some(
                        (name) => name.toLowerCase() === 'idempotent-replayed',
                    );

                return isReplayed ? false : undefined;
            },
            onFinish: () => {
                setBusy(false);

                if (isReplayed) {
                    router.visit(window.location.pathname, {
                        preserveScroll: true,
                        preserveState: (page) => page.component === component,
                        // Only now it is known. The same form again: neither a success nor nothing.
                        onSuccess: (page) => {
                            options.onAnswer?.();

                            if (page.component === component) {
                                setErrors({
                                    form: t('feedback.failed.not_done'),
                                });
                            }
                        },
                    });
                }
            },
        });
    };

    return { busy, submits, errors, setErrors, setSubmits, send };
}
