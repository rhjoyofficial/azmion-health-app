// AD-38 Brand (plan-WP-09 decisions 25 to 28 and 56; spec/06 AD-38, CR-12). The five brand keys
// in one form: product name, Bangla name, logo (PNG only, re-encoded by the server; empty = the
// bundled mark), the colour tokens and the support phone. Every change asks the server for a
// preview (CSS variables and contrast pairs, decision 27); Save stays off while a pair fails or a
// colour is not #RRGGBB, and the server refuses anyway. One save writes every key with one
// reason, a fresh step-up and the brand version the page showed (decision 26). The logo the
// admin uploads is not public until a save names it (decision 28). The typed values and the brand
// version they stand on are one snapshot (kit/data/versioned-form), since one save writes them all.
import { Link, usePage } from '@inertiajs/react';
import { Check, History, TriangleAlert } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { BrandPreview } from '@/kit/admin/brand-preview';
import { requestJson } from '@/kit/admin/request-json';
import { ChangedElsewhere, useVersionedForm } from '@/kit/data/versioned-form';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FilePicker } from '@/kit/forms/file-picker';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import { BUNDLED_MARK_URL } from '@/kit/navigation/brand-logo';
import type { BrandPageProps, ContrastPair } from '@/types/admin-pages';

const HEX = /^#[0-9A-Fa-f]{6}$/;
const LOGO_MAX_BYTES = 1024 * 1024;
const PREVIEW_DELAY_MS = 300;

type PreviewAnswer = {
    cssVars?: Record<string, string>;
    contrast?: ContrastPair[];
    /** What the typed names cost in SMS; they never block the save. */
    warnings?: string[];
};

type BrandForm = {
    nameEn: string;
    nameBn: string;
    tokens: Record<string, string>;
    supportPhone: string;
    logo: BrandPageProps['values']['logo'];
};

/** Equal as the server would store it: words trimmed, colours in any case, the logo by its file. */
function sameBrand(a: BrandForm, b: BrandForm): boolean {
    const names = new Set([...Object.keys(a.tokens), ...Object.keys(b.tokens)]);

    return (
        a.nameEn.trim() === b.nameEn.trim() &&
        a.nameBn.trim() === b.nameBn.trim() &&
        a.supportPhone.trim() === b.supportPhone.trim() &&
        (a.logo?.fileId ?? null) === (b.logo?.fileId ?? null) &&
        [...names].every(
            (name) =>
                a.tokens[name]?.toLowerCase() === b.tokens[name]?.toLowerCase(),
        )
    );
}

export default function BrandIndex({
    values,
    brandVersion,
    tokenNames,
    contrast: savedContrast,
    actions,
}: BrandPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { props } = usePage();
    const errors = (props.errors ?? {}) as Record<string, string>;
    const { run, dialog } = useAdminRun();
    const logoInputId = useId();

    const form = useVersionedForm<BrandForm>(
        {
            version: brandVersion,
            values: {
                nameEn: values.nameEn,
                nameBn: values.nameBn,
                tokens: Object.fromEntries(
                    tokenNames.map((name) => [
                        name,
                        values.colourTokens[name] ?? '',
                    ]),
                ),
                supportPhone: values.supportPhone,
                logo: values.logo,
            },
        },
        sameBrand,
    );
    const { nameEn, nameBn, tokens, supportPhone, logo } = form.typed;
    const set = (change: Partial<BrandForm>) =>
        form.setTyped((current) => ({ ...current, ...change }));
    const [logoError, setLogoError] = useState<string>();
    const [uploading, setUploading] = useState(false);
    const [cssVars, setCssVars] = useState<Record<string, string>>({});
    const [contrast, setContrast] = useState<ContrastPair[]>(savedContrast);
    const [warnings, setWarnings] = useState<string[]>([]);
    // `again`: "Try again" was pressed and its answer is not here yet.
    const [preview, setPreview] = useState({ failed: false, again: false });
    const [tries, setTries] = useState(0);
    const [confirming, setConfirming] = useState(false);
    const [busy, setBusy] = useState(false);
    const first = useRef(true);

    const badTokens = tokenNames.filter(
        (name) => !HEX.test(tokens[name] ?? ''),
    );
    const failing = contrast.filter((pair) => !pair.passes);
    const nameValid = nameEn.trim().length >= 2 && nameEn.trim().length <= 40;
    const canSave =
        failing.length === 0 &&
        badTokens.length === 0 &&
        nameValid &&
        !form.outdated &&
        !busy;
    const logoFileId = logo?.fileId ?? null;
    const tokensKey = JSON.stringify(tokens);

    useEffect(() => {
        if (first.current) {
            first.current = false;

            return;
        }

        const colourTokens = JSON.parse(tokensKey) as Record<string, string>;

        if (Object.values(colourTokens).some((value) => !HEX.test(value))) {
            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            void requestJson<PreviewAnswer>(actions.preview, {
                body: { nameEn, nameBn, colourTokens, logoFileId },
                signal: controller.signal,
            }).then((result) => {
                // A newer one is on its way: what became of this one says nothing.
                if (controller.signal.aborted) {
                    return;
                }

                // A name the server refuses is said at its field, and trying again would not help.
                setPreview({ failed: !result.ok && nameValid, again: false });

                if (!result.ok) {
                    return;
                }

                if (
                    result.data.cssVars &&
                    typeof result.data.cssVars === 'object'
                ) {
                    setCssVars(result.data.cssVars);
                }

                if (Array.isArray(result.data.contrast)) {
                    setContrast(result.data.contrast);
                }

                setWarnings(
                    Array.isArray(result.data.warnings)
                        ? result.data.warnings
                        : [],
                );
            });
        }, PREVIEW_DELAY_MS);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [
        nameEn,
        nameBn,
        nameValid,
        tokensKey,
        logoFileId,
        actions.preview,
        tries,
    ]);

    const uploadLogo = async (file: File) => {
        setLogoError(undefined);

        if (file.type !== 'image/png' || file.size > LOGO_MAX_BYTES) {
            setLogoError(t('admin_brand.logo.refused'));

            return;
        }

        setUploading(true);
        const upload = new FormData();
        upload.append('file', file);
        const result = await requestJson<{ fileId: string; url: string }>(
            actions.uploadLogo,
            { body: upload },
        );
        setUploading(false);

        if (!result.ok) {
            setLogoError(
                result.errors.file ??
                    result.message ??
                    t('admin_brand.logo.failed'),
            );

            return;
        }

        set({ logo: { fileId: result.data.fileId, url: result.data.url } });
    };

    const save = (reason?: string) => {
        run(
            {
                method: 'put',
                url: actions.save,
                data: {
                    nameEn: nameEn.trim(),
                    nameBn: nameBn.trim(),
                    colourTokens: tokens,
                    supportPhone: supportPhone.trim(),
                    logoFileId,
                    // The version these values stand on, never a newer one.
                    brandVersion: form.version,
                    reason,
                },
            },
            {
                onSuccess: () => setConfirming(false),
                onDeferred: () => setConfirming(false),
                onFinish: () => setBusy(false),
            },
        );
    };

    const cost =
        warnings.length > 0 ? (
            <Alert tone="warning" title={t('admin_brand.name_cost')}>
                {warnings.map((one) => (
                    <p key={one}>{one}</p>
                ))}
            </Alert>
        ) : null;

    return (
        <AdminPage
            title={t('admin_brand.title')}
            description={t('admin_brand.description')}
            actions={
                <>
                    <Button asChild variant="secondary" icon={History}>
                        <Link href={actions.history}>
                            {t('admin_brand.history.title')}
                        </Link>
                    </Button>
                    <Button
                        disabled={!canSave}
                        onClick={() => setConfirming(true)}
                    >
                        {t('common.actions.save')}
                    </Button>
                </>
            }
            dialog={dialog}
        >
            {errors.stale_write ? (
                <Alert tone="danger" title={errors.stale_write} announce />
            ) : null}
            {form.outdated ? <ChangedElsewhere onReload={form.refill} /> : null}
            <div className="grid gap-6 xl:grid-cols-2">
                <AdminCard
                    title={t('admin_brand.identity')}
                    description={t('admin_brand.identity_note')}
                >
                    <FormField
                        label={t('admin_brand.name_en')}
                        error={
                            errors.nameEn ??
                            (nameValid
                                ? undefined
                                : t('admin_brand.name_error'))
                        }
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                lang="en"
                                maxLength={40}
                                value={nameEn}
                                onChange={(event) =>
                                    set({ nameEn: event.target.value })
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_brand.name_bn')}
                        hint={t('admin_brand.name_bn_hint')}
                        error={errors.nameBn}
                        optional
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                lang="bn"
                                maxLength={40}
                                value={nameBn}
                                onChange={(event) =>
                                    set({ nameBn: event.target.value })
                                }
                            />
                        )}
                    </FormField>
                    {cost}
                    <div className="flex flex-col gap-2">
                        <p className="text-label text-text-primary">
                            {t('admin_brand.logo.title')}
                        </p>
                        <div className="flex items-center gap-3">
                            <img
                                src={logo?.url ?? BUNDLED_MARK_URL}
                                alt={t('admin_brand.logo.current')}
                                className="size-16 rounded-md border border-border-default object-contain p-1"
                            />
                            <span className="text-small text-text-secondary">
                                {logo
                                    ? t('admin_brand.logo.uploaded')
                                    : t('admin_brand.logo.bundled')}
                            </span>
                        </div>
                        <label
                            htmlFor={logoInputId}
                            className="text-label text-text-primary"
                        >
                            {t('admin_brand.logo.file')}
                        </label>
                        <p
                            id={`${logoInputId}-hint`}
                            className="text-small text-text-secondary"
                        >
                            {t('admin_brand.logo.hint')}
                        </p>
                        <FilePicker
                            id={logoInputId}
                            accept="image/png"
                            disabled={uploading}
                            aria-describedby={`${logoInputId}-hint`}
                            onChange={(event) => {
                                const file = event.target.files?.[0];
                                event.target.value = '';

                                if (file) {
                                    void uploadLogo(file);
                                }
                            }}
                        />
                        <FieldError id={`${logoInputId}-error`}>
                            {logoError ?? errors.logoFileId}
                        </FieldError>
                        {logo ? (
                            <Button
                                size="sm"
                                variant="ghost"
                                className="self-start"
                                onClick={() => set({ logo: null })}
                            >
                                {t('admin_brand.logo.use_bundled')}
                            </Button>
                        ) : null}
                    </div>
                    <FormField
                        label={t('admin_brand.support_phone')}
                        hint={t('admin_brand.support_phone_hint')}
                        error={errors.supportPhone}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                inputMode="tel"
                                autoComplete="off"
                                maxLength={20}
                                value={supportPhone}
                                onChange={(event) =>
                                    set({ supportPhone: event.target.value })
                                }
                            />
                        )}
                    </FormField>
                </AdminCard>

                <AdminCard
                    title={t('admin_brand.preview.title')}
                    description={t('admin_brand.version', {
                        n: format.number(brandVersion),
                    })}
                >
                    {preview.failed && badTokens.length === 0 ? (
                        <Alert
                            tone="warning"
                            announce
                            title={t('admin_brand.preview.failed')}
                        >
                            <Button
                                variant="secondary"
                                className="mt-2"
                                loading={preview.again}
                                onClick={() => {
                                    setPreview({ failed: true, again: true });
                                    setTries((count) => count + 1);
                                }}
                            >
                                {t('common.actions.retry')}
                            </Button>
                        </Alert>
                    ) : null}
                    <BrandPreview
                        name={nameEn || values.nameEn}
                        logoUrl={logo?.url ?? null}
                        supportPhone={supportPhone}
                        cssVars={cssVars}
                    />
                </AdminCard>
            </div>

            <AdminCard
                title={t('admin_brand.colours')}
                description={t('admin_brand.colours_note')}
            >
                <div className="grid gap-4 md:grid-cols-2">
                    {tokenNames.map((name) => (
                        <FormField
                            key={name}
                            label={name}
                            error={
                                errors[`colourTokens.${name}`] ??
                                (badTokens.includes(name)
                                    ? t('admin_brand.colour_error')
                                    : undefined)
                            }
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    className="text-mono"
                                    maxLength={7}
                                    autoComplete="off"
                                    value={tokens[name] ?? ''}
                                    onChange={(event) =>
                                        form.setTyped((current) => ({
                                            ...current,
                                            tokens: {
                                                ...current.tokens,
                                                [name]: event.target.value,
                                            },
                                        }))
                                    }
                                />
                            )}
                        </FormField>
                    ))}
                </div>
                <ul className="flex flex-col gap-2">
                    {contrast.map((pair) => (
                        <li
                            key={pair.name}
                            className="flex flex-wrap items-center justify-between gap-2 border-b border-border-default pb-2 last:border-b-0"
                        >
                            <span className="text-mono text-text-primary">
                                {pair.name}
                            </span>
                            <span className="flex flex-wrap items-center gap-2">
                                <span className="text-body text-text-secondary">
                                    {t('admin_brand.ratio', {
                                        ratio: pair.ratio.toFixed(1),
                                    })}
                                </span>
                                {pair.passes ? (
                                    <Badge tone="success" icon={Check}>
                                        {t('admin_brand.contrast.passes')}
                                    </Badge>
                                ) : (
                                    <Badge tone="danger" icon={TriangleAlert}>
                                        {t('admin_brand.contrast.fails')}
                                    </Badge>
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
                {failing.length > 0 ? (
                    <Alert
                        tone="danger"
                        title={t('admin_brand.contrast.fails')}
                    >
                        {t('admin_brand.contrast.save_off')}
                    </Alert>
                ) : null}
            </AdminCard>

            <ConfirmDialog
                open={confirming}
                onOpenChange={setConfirming}
                title={t('admin_brand.save.title')}
                description={t('admin_brand.save.body', {
                    n: format.number(brandVersion),
                })}
                confirmLabel={t('admin_brand.save.confirm')}
                busy={busy}
                reasonRequired={{
                    minLength: 1,
                    maxLength: 500,
                    label: t('admin_common.reason.label'),
                }}
                onConfirm={(reason) => {
                    setBusy(true);
                    save(reason);
                }}
            >
                {cost}
            </ConfirmDialog>
        </AdminPage>
    );
}
