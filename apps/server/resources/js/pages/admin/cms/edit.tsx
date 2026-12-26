// The CMS editor of AD-39 / AD-40 (plan-WP-09 decisions 39 to 44). One language of one slug: the
// other language is a link (each publishes on its own). Every save is a new version based on the
// version the page showed (`basedOnVersion`, decision 40). Publish now or at a time (decision 41),
// Unpublish ("mark draft"), the legal-draft flag and "Publish as final" for the admin with a
// fresh step-up (decision 43), and the order on the website for service, faq and legal entries
// (decision 42a: no reason, the row version only). The preview uses the same renderer as the
// apps: text nodes only. Delete image (decision 44, WP-09 step 4 F-C2): only for a picture the
// server sent a link for (`imageDeleteUrls`, or the `deleteUrl` of an upload on this page), with a
// reason; a refusal (image_in_use) stays in the dialog, a picture taken back shows words.
// Every write here keeps the page, so a newer version (someone else's, or one made by Restore) can
// arrive under the editor. The text with the version it is based on, and the order with the row
// version, are therefore one snapshot each (kit/data/versioned-form). A long text is not thrown
// away when it is outdated: it stays to be copied, and saving waits until the fresh values are loaded.
import { Link, router, usePage } from '@inertiajs/react';
import { History, ImageOff, Save } from 'lucide-react';
import { useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { CmsBlockEditor } from '@/kit/content/cms-block-editor';
import type { CmsImageBlock } from '@/kit/content/cms-block-editor';
import { CmsBlocks } from '@/kit/content/cms-blocks';
import { ChangedElsewhere, useVersionedForm } from '@/kit/data/versioned-form';
import type { Versioned } from '@/kit/data/versioned-form';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { fieldBox } from '@/kit/forms/field-styles';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import { cn } from '@/lib/utils';
import type { CmsBlock, CmsEditPageProps, CmsKind } from '@/types/admin-pages';

const ORDERED_KINDS: CmsKind[] = ['service', 'faq', 'legal'];

const REASON = { minLength: 1, maxLength: 500 };

type CmsText = {
    title: string;
    summary: string;
    blocks: CmsBlock[];
    seoTitle: string;
    seoDescription: string;
};

/** The text of the newest version with its number: what the editor starts from. */
function textOf(draft: CmsEditPageProps['draft']): Versioned<CmsText> {
    return {
        version: draft.versionNo,
        values: {
            title: draft.title,
            summary: draft.summary ?? '',
            blocks: draft.blocks,
            seoTitle: draft.seo.title ?? '',
            seoDescription: draft.seo.description ?? '',
        },
    };
}

/** Without the display link of a picture: the server makes it anew and never stores it. */
const storedBlocks = (blocks: CmsBlock[]) =>
    JSON.stringify(
        blocks.map((block) =>
            block.type === 'image' ? { ...block, url: null } : block,
        ),
    );

const sameText = (a: CmsText, b: CmsText) =>
    a.title.trim() === b.title.trim() &&
    a.summary.trim() === b.summary.trim() &&
    a.seoTitle.trim() === b.seoTitle.trim() &&
    a.seoDescription.trim() === b.seoDescription.trim() &&
    storedBlocks(a.blocks) === storedBlocks(b.blocks);

const sameOrder = (a: string, b: string) => a.trim() === b.trim();

export default function CmsEdit({
    entry,
    sibling,
    draft,
    versions,
    canPublishAsFinal,
    canClearLegalDraft,
    imageDeleteUrls,
    actions,
}: CmsEditPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { props } = usePage();
    const pageErrors = (props.errors ?? {}) as Record<string, string>;
    const { run, dialog } = useAdminRun();
    const previewId = useId();
    const scheduleId = useId();

    const text = useVersionedForm(textOf(draft), sameText);
    const { title, summary, blocks, seoTitle, seoDescription } = text.typed;
    const setText = (change: Partial<CmsText>) =>
        text.setTyped((current) => ({ ...current, ...change }));
    const [scheduleAt, setScheduleAt] = useState('');
    const order = useVersionedForm(
        { version: entry.version, values: String(entry.sort) },
        sameOrder,
    );
    const sort = order.typed;
    const [busy, setBusy] = useState(false);
    const [legalDialog, setLegalDialog] = useState(false);
    // Delete links of pictures uploaded on this page, and the pictures taken back since it loaded.
    const [uploadedDeletes, setUploadedDeletes] = useState<
        Record<string, string>
    >({});
    const [takenBack, setTakenBack] = useState<ReadonlySet<string>>(
        () => new Set(),
    );
    const [toDelete, setToDelete] = useState<string | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [deleteError, setDeleteError] = useState<string>();

    const newest =
        versions.find((version) => version.versionNo === draft.versionNo) ??
        versions[0];
    const language = t(`common.language.${entry.locale}`);
    const sortValue = Number(sort);
    const sortValid =
        /^[0-9]{1,4}$/.test(sort) && sortValue >= 0 && sortValue <= 9999;
    const busyOptions = {
        onStart: () => setBusy(true),
        onFinish: () => setBusy(false),
    };

    const saveDraft = () => {
        router.post(
            actions.saveVersion,
            {
                title: title.trim(),
                summary: summary.trim() === '' ? null : summary.trim(),
                blocks,
                seo: {
                    title: seoTitle.trim() === '' ? null : seoTitle.trim(),
                    description:
                        seoDescription.trim() === ''
                            ? null
                            : seoDescription.trim(),
                },
                // The version this text was typed on, never a newer one.
                basedOnVersion: text.version,
            },
            {
                preserveScroll: true,
                ...busyOptions,
                onSuccess: (page) =>
                    text.saved(
                        textOf(
                            (page.props as unknown as CmsEditPageProps).draft,
                        ),
                        text.typed,
                    ),
            },
        );
    };

    const publish = (extra: Record<string, unknown>) => {
        if (!newest) {
            return;
        }

        run(
            {
                method: 'post',
                url: actions.publish,
                data: { versionId: newest.id, ...extra },
            },
            { onFinish: () => setBusy(false) },
        );
    };

    const errorList = Object.entries(pageErrors).filter(
        ([field, words]) => field !== 'stale_write' && words !== '',
    );

    const deleteUrlOf = (fileId: string): string | null =>
        takenBack.has(fileId)
            ? null
            : (imageDeleteUrls[fileId] ?? uploadedDeletes[fileId] ?? null);

    const imageActions = (block: CmsImageBlock) =>
        block.url !== null && deleteUrlOf(block.fileId) !== null ? (
            <Button
                size="sm"
                variant="secondary"
                icon={ImageOff}
                className="self-start"
                onClick={() => {
                    setDeleteError(undefined);
                    setToDelete(block.fileId);
                }}
            >
                {t('admin_cms.image.delete')}
            </Button>
        ) : null;

    const deleteImage = (reason?: string) => {
        const fileId = toDelete;
        const url = fileId === null ? null : deleteUrlOf(fileId);

        if (fileId === null || url === null) {
            return;
        }

        setDeleting(true);
        setDeleteError(undefined);
        run(
            { method: 'delete', url, data: { reason } },
            {
                onSuccess: () => {
                    setTakenBack((current) => new Set(current).add(fileId));
                    text.setTyped((current) => ({
                        ...current,
                        blocks: current.blocks.map((block) =>
                            block.type === 'image' && block.fileId === fileId
                                ? { ...block, url: null }
                                : block,
                        ),
                    }));
                    setToDelete(null);
                },
                onError: (errors) =>
                    setDeleteError(
                        errors.file ??
                            errors.reason ??
                            t('admin_cms.image.delete_failed'),
                    ),
                onDeferred: () => setToDelete(null),
                onFinish: () => setDeleting(false),
            },
        );
    };

    return (
        <AdminPage
            title={draft.title || t('admin_cms.edit.untitled')}
            description={t('admin_cms.edit.description', {
                kind: t(`admin_cms.kind.${entry.kind}`),
                slug: `/${entry.slug}`,
                language,
            })}
            back={{ href: actions.back, label: t('admin_common.back') }}
            // The editor's address (/admin/cms/entries/{id}) sits under no menu item: a post belongs
            // to Blog, every other kind to Website pages (else the menu falls back to Home).
            activeKey={entry.kind === 'post' ? 'blog' : 'pages'}
            actions={
                <Button asChild variant="secondary" icon={History}>
                    <Link href={actions.history}>
                        {t('admin_common.history')}
                    </Link>
                </Button>
            }
            dialog={dialog}
        >
            <nav
                aria-label={t('admin_cms.edit.languages')}
                className="flex flex-wrap items-center gap-3"
            >
                <span
                    aria-current="page"
                    className="rounded-md bg-surface-primary-subtle px-3 py-2 text-label text-text-link"
                >
                    {language}
                </span>
                {sibling ? (
                    <Link
                        href={sibling.editUrl}
                        className="rounded-md px-3 py-2 text-label text-text-link underline-offset-4 hover:underline"
                    >
                        {t(`common.language.${sibling.locale}`)}
                    </Link>
                ) : null}
            </nav>

            {pageErrors.stale_write ? (
                <Alert tone="danger" title={pageErrors.stale_write} announce />
            ) : null}
            {errorList.length > 0 ? (
                <Alert tone="danger" title={t('admin_cms.edit.errors')}>
                    <ul className="list-disc ps-5">
                        {errorList.map(([field, message]) => (
                            <li key={field}>{message}</li>
                        ))}
                    </ul>
                </Alert>
            ) : null}

            <div className="grid gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <div className="flex min-w-0 flex-col gap-6">
                    <AdminCard
                        title={t('admin_cms.edit.text')}
                        description={t('admin_common.version', {
                            n: draft.versionNo,
                        })}
                    >
                        {text.outdated ? (
                            <ChangedElsewhere onReload={text.refill} />
                        ) : null}
                        <FormField
                            label={t('admin_cms.edit.title')}
                            error={pageErrors.title}
                            required
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    maxLength={200}
                                    lang={entry.locale}
                                    value={title}
                                    onChange={(event) =>
                                        setText({ title: event.target.value })
                                    }
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t('admin_cms.edit.summary')}
                            error={pageErrors.summary}
                            optional
                        >
                            {(control) => (
                                <Textarea
                                    {...control}
                                    rows={2}
                                    maxLength={500}
                                    lang={entry.locale}
                                    value={summary}
                                    onChange={(event) =>
                                        setText({ summary: event.target.value })
                                    }
                                />
                            )}
                        </FormField>
                        <CmsBlockEditor
                            blocks={blocks}
                            onChange={(next) => setText({ blocks: next })}
                            uploadUrl={actions.uploadImage}
                            onImageUploaded={(fileId, deleteUrl) =>
                                setUploadedDeletes((current) => ({
                                    ...current,
                                    [fileId]: deleteUrl,
                                }))
                            }
                            imageActions={imageActions}
                        />
                        <FormField
                            label={t('admin_cms.edit.seo_title')}
                            optional
                        >
                            {(control) => (
                                <TextInput
                                    {...control}
                                    maxLength={70}
                                    value={seoTitle}
                                    onChange={(event) =>
                                        setText({
                                            seoTitle: event.target.value,
                                        })
                                    }
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t('admin_cms.edit.seo_description')}
                            optional
                        >
                            {(control) => (
                                <Textarea
                                    {...control}
                                    rows={2}
                                    maxLength={160}
                                    value={seoDescription}
                                    onChange={(event) =>
                                        setText({
                                            seoDescription: event.target.value,
                                        })
                                    }
                                />
                            )}
                        </FormField>
                        <Button
                            icon={Save}
                            className="self-start"
                            loading={busy}
                            disabled={title.trim() === '' || text.outdated}
                            onClick={saveDraft}
                        >
                            {t('admin_cms.save_draft')}
                        </Button>
                    </AdminCard>

                    <section
                        aria-labelledby={previewId}
                        className="flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4"
                    >
                        <h2
                            id={previewId}
                            className="text-h2 text-text-primary"
                        >
                            {t('admin_cms.preview')}
                        </h2>
                        <div
                            lang={entry.locale}
                            className="flex flex-col gap-4"
                        >
                            <p className="text-h2 text-text-primary">{title}</p>
                            {summary ? (
                                <p className="text-body-l text-text-secondary">
                                    {summary}
                                </p>
                            ) : null}
                            <CmsBlocks blocks={blocks} />
                        </div>
                    </section>
                </div>

                <div className="flex min-w-0 flex-col gap-6">
                    <AdminCard title={t('admin_cms.publish.title')}>
                        <p className="text-body text-text-primary">
                            {entry.status === 'published' &&
                            entry.publishedVersionNo !== null
                                ? t('admin_cms.publish.live', {
                                      n: entry.publishedVersionNo,
                                  })
                                : t('admin_cms.publish.not_live')}
                        </p>
                        {entry.scheduledFor &&
                        entry.scheduledVersionNo !== null ? (
                            <p className="text-body text-text-secondary">
                                {t('admin_cms.publish.scheduled', {
                                    n: entry.scheduledVersionNo,
                                    when: `${format.date(entry.scheduledFor)} ${format.time(entry.scheduledFor)}`,
                                })}
                            </p>
                        ) : null}
                        <div className="flex flex-wrap gap-3">
                            <Button
                                disabled={!newest || busy}
                                onClick={() => publish({})}
                            >
                                {t('admin_cms.publish.now')}
                            </Button>
                            {entry.status === 'published' ? (
                                <Button
                                    variant="secondary"
                                    disabled={busy}
                                    onClick={() =>
                                        run({
                                            method: 'post',
                                            url: actions.unpublish,
                                            data: {},
                                        })
                                    }
                                >
                                    {t('admin_cms.publish.unpublish')}
                                </Button>
                            ) : null}
                        </div>
                        <div className="flex flex-col gap-1.5">
                            <label
                                htmlFor={scheduleId}
                                className="text-label text-text-primary"
                            >
                                {t('admin_cms.publish.on')}
                            </label>
                            <p
                                id={`${scheduleId}-hint`}
                                className="text-small text-text-secondary"
                            >
                                {t('admin_cms.publish.on_hint')}
                            </p>
                            <input
                                id={scheduleId}
                                type="datetime-local"
                                aria-describedby={`${scheduleId}-hint`}
                                value={scheduleAt}
                                onChange={(event) =>
                                    setScheduleAt(event.target.value)
                                }
                                className={cn(fieldBox, 'min-h-touch')}
                            />
                            <Button
                                variant="secondary"
                                className="self-start"
                                disabled={!newest || scheduleAt === '' || busy}
                                onClick={() =>
                                    publish({
                                        scheduledFor: scheduleAt.replace(
                                            'T',
                                            ' ',
                                        ),
                                    })
                                }
                            >
                                {t('admin_cms.publish.at_time')}
                            </Button>
                        </div>
                        {entry.kind === 'legal' && canPublishAsFinal ? (
                            <div className="flex flex-col gap-2">
                                <p className="text-small text-text-secondary">
                                    {t('admin_cms.publish.final_note')}
                                </p>
                                <Button
                                    variant="secondary"
                                    className="self-start"
                                    disabled={!newest || busy}
                                    onClick={() => publish({ asFinal: true })}
                                >
                                    {t('admin_cms.publish.as_final')}
                                </Button>
                            </div>
                        ) : null}
                    </AdminCard>

                    {actions.legalDraft !== null &&
                    (entry.kind === 'legal' || entry.isLegalDraft) ? (
                        <AdminCard title={t('admin_cms.legal_draft')}>
                            <p className="text-body text-text-primary">
                                {entry.isLegalDraft
                                    ? t('admin_cms.legal.is_draft')
                                    : t('admin_cms.legal.is_final')}
                            </p>
                            {entry.isLegalDraft ? (
                                <Badge tone="warning" className="self-start">
                                    {t('admin_cms.legal_draft')}
                                </Badge>
                            ) : null}
                            {entry.isLegalDraft && canClearLegalDraft ? (
                                <Button
                                    variant="secondary"
                                    className="self-start"
                                    onClick={() => setLegalDialog(true)}
                                >
                                    {t('admin_cms.legal.clear')}
                                </Button>
                            ) : null}
                            {!entry.isLegalDraft ? (
                                <Button
                                    variant="secondary"
                                    className="self-start"
                                    onClick={() => setLegalDialog(true)}
                                >
                                    {t('admin_cms.legal.set')}
                                </Button>
                            ) : null}
                        </AdminCard>
                    ) : null}

                    {ORDERED_KINDS.includes(entry.kind) ? (
                        <AdminCard title={t('admin_cms.order.label')}>
                            {order.outdated ? (
                                <ChangedElsewhere onReload={order.refill} />
                            ) : null}
                            <FormField
                                label={t('admin_cms.order.label')}
                                hint={t('admin_cms.order.help')}
                                error={
                                    sortValid
                                        ? pageErrors.sort
                                        : t('admin_cms.order.error')
                                }
                            >
                                {(control) => (
                                    <TextInput
                                        {...control}
                                        inputMode="numeric"
                                        maxLength={4}
                                        value={sort}
                                        onChange={(event) =>
                                            order.setTyped(event.target.value)
                                        }
                                    />
                                )}
                            </FormField>
                            <Button
                                variant="secondary"
                                className="self-start"
                                disabled={!sortValid || order.outdated}
                                onClick={() =>
                                    router.visit(actions.order, {
                                        method: 'patch',
                                        data: {
                                            sort: sortValue,
                                            version: order.version,
                                        },
                                        preserveScroll: true,
                                        // The text beside it is not saved by this: keep it, also
                                        // after a stale answer (both forms are versioned).
                                        preserveState: true,
                                        onSuccess: (page) => {
                                            const stored = (
                                                page.props as Partial<CmsEditPageProps>
                                            ).entry;

                                            if (stored) {
                                                order.saved(
                                                    {
                                                        version: stored.version,
                                                        values: String(
                                                            stored.sort,
                                                        ),
                                                    },
                                                    sort,
                                                );
                                            }
                                        },
                                    })
                                }
                            >
                                {t('admin_cms.order.save')}
                            </Button>
                        </AdminCard>
                    ) : null}

                    <AdminCard title={t('admin_cms.versions.title')}>
                        <ul className="flex flex-col gap-3">
                            {versions.map((version) => (
                                <li
                                    key={version.id}
                                    className="flex flex-wrap items-center justify-between gap-3 border-b border-border-default pb-3 last:border-b-0"
                                >
                                    <span className="flex flex-col gap-1">
                                        <span className="flex flex-wrap items-center gap-2 text-body-strong text-text-primary">
                                            {t('admin_common.version', {
                                                n: version.versionNo,
                                            })}
                                            {version.isPublished ? (
                                                <Badge tone="success">
                                                    {t(
                                                        'admin_cms.status.published',
                                                    )}
                                                </Badge>
                                            ) : null}
                                            {version.isScheduled ? (
                                                <Badge tone="info">
                                                    {t(
                                                        'admin_cms.versions.scheduled',
                                                    )}
                                                </Badge>
                                            ) : null}
                                        </span>
                                        <span className="text-small text-text-secondary">
                                            {t('admin_common.who_when', {
                                                who: version.editedBy,
                                                when: `${format.date(version.createdAt)} ${format.time(version.createdAt)}`,
                                            })}
                                        </span>
                                    </span>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() =>
                                            run({
                                                method: 'post',
                                                url: version.restoreUrl,
                                                data: {},
                                            })
                                        }
                                    >
                                        {t('admin_cms.versions.restore')}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </AdminCard>
                </div>
            </div>

            <ConfirmDialog
                open={toDelete !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setToDelete(null);
                    }
                }}
                tone="danger"
                title={t('admin_cms.image.delete')}
                description={t('admin_cms.image.delete_body')}
                confirmLabel={t('admin_cms.image.delete')}
                busy={deleting}
                reasonRequired={{
                    ...REASON,
                    label: t('admin_common.reason.label'),
                }}
                onConfirm={deleteImage}
            >
                {deleteError ? (
                    <Alert tone="danger" title={deleteError} />
                ) : null}
            </ConfirmDialog>

            <ConfirmDialog
                open={legalDialog}
                onOpenChange={setLegalDialog}
                title={
                    entry.isLegalDraft
                        ? t('admin_cms.legal.clear_title')
                        : t('admin_cms.legal.set_title')
                }
                description={
                    entry.isLegalDraft
                        ? t('admin_cms.legal.clear_body')
                        : t('admin_cms.legal.set_body')
                }
                confirmLabel={
                    entry.isLegalDraft
                        ? t('admin_cms.legal.clear')
                        : t('admin_cms.legal.set')
                }
                reasonRequired={{
                    ...REASON,
                    label: t('admin_common.reason.label'),
                }}
                onConfirm={(reason) => {
                    if (actions.legalDraft === null) {
                        return;
                    }

                    run(
                        {
                            method: 'post',
                            url: actions.legalDraft,
                            data: { set: !entry.isLegalDraft, reason },
                        },
                        {
                            onSuccess: () => setLegalDialog(false),
                            onDeferred: () => setLegalDialog(false),
                        },
                    );
                }}
            />
        </AdminPage>
    );
}
