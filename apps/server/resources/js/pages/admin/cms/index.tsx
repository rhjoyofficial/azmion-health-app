// AD-39 Pages and AD-40 Blog (plan-WP-09 decisions 42, 42a, 43; spec/06 AD-39, AD-40). One row
// per slug: the bn and en entries side by side (each language publishes on its own), the kind,
// the order on the website for service, faq and legal rows, the legal-draft marker and a
// scheduled time. "New page" / "New article" creates both languages at once. No approval step:
// the plan has draft, publish now or at a time, and mark draft (Figma items 12, 13).
import { Link, router } from '@inertiajs/react';
import { FilePlus2 } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { Sheet } from '@/kit/feedback/sheet';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import { useNextPage } from '@/lib/next-page';
import type {
    CmsIndexPageProps,
    CmsKind,
    CmsLanguageCell,
    CmsSlugRow,
} from '@/types/admin-pages';

/** Kinds whose list order on the website is the order number (decision 42a). */
const ORDERED_KINDS: CmsKind[] = ['service', 'faq', 'legal'];

const SLUG = /^[a-z0-9]+(-[a-z0-9]+)*$/;

function LanguageCell({ cell }: { cell: CmsLanguageCell | null }) {
    const { t } = useI18n();
    const format = useFormat();

    if (!cell) {
        return (
            <span className="text-small text-text-secondary">
                {t('admin_cms.not_written')}
            </span>
        );
    }

    return (
        <span className="flex flex-col items-start gap-1">
            <Link
                href={cell.editUrl}
                className="text-body-strong text-text-link underline-offset-4 hover:underline"
            >
                {cell.title}
            </Link>
            <span className="flex flex-wrap gap-1">
                <Badge
                    tone={cell.status === 'published' ? 'success' : 'neutral'}
                >
                    {t(`admin_cms.status.${cell.status}`)}
                </Badge>
                {cell.isLegalDraft ? (
                    <Badge tone="warning">{t('admin_cms.legal_draft')}</Badge>
                ) : null}
            </span>
            {cell.scheduledFor ? (
                <span className="text-small text-text-secondary">
                    {t('admin_cms.scheduled_for', {
                        when: `${format.date(cell.scheduledFor)} ${format.time(cell.scheduledFor)}`,
                    })}
                </span>
            ) : null}
        </span>
    );
}

function NewEntrySheet({
    open,
    onOpenChange,
    type,
    kinds,
    createUrl,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    type: CmsIndexPageProps['type'];
    kinds: CmsKind[];
    createUrl: string;
}) {
    const { t } = useI18n();
    const [kind, setKind] = useState<CmsKind>(kinds[0] ?? 'page');
    const [slug, setSlug] = useState('');
    const [titleBn, setTitleBn] = useState('');
    const [titleEn, setTitleEn] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const nextPage = useNextPage();

    const submit = () => {
        const found: Record<string, string> = {};

        if (!SLUG.test(slug) || slug.length > 80) {
            found.slug = t('admin_cms.new.slug_error');
        }

        if (titleBn.trim() === '' || titleBn.length > 200) {
            found.titleBn = t('admin_cms.new.title_error');
        }

        if (titleEn.trim() === '' || titleEn.length > 200) {
            found.titleEn = t('admin_cms.new.title_error');
        }

        setErrors(found);

        if (Object.keys(found).length > 0) {
            return;
        }

        router.post(
            createUrl,
            { kind, slug, titleBn: titleBn.trim(), titleEn: titleEn.trim() },
            nextPage({
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: (sent) => setErrors(sent as Record<string, string>),
                onSuccess: () => onOpenChange(false),
            }),
        );
    };

    return (
        <Sheet
            open={open}
            onOpenChange={onOpenChange}
            title={t(`admin_cms.new.title_${type}`)}
            description={t('admin_cms.new.description')}
        >
            <form
                noValidate
                className="flex flex-col gap-4 px-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    submit();
                }}
            >
                {kinds.length > 1 ? (
                    <FormField
                        label={t('admin_cms.new.kind')}
                        error={errors.kind}
                    >
                        {(control) => (
                            <Select
                                {...control}
                                value={kind}
                                onChange={(event) =>
                                    setKind(event.target.value as CmsKind)
                                }
                                options={kinds.map((item) => ({
                                    value: item,
                                    label: t(`admin_cms.kind.${item}`),
                                }))}
                            />
                        )}
                    </FormField>
                ) : null}
                <FormField
                    label={t('admin_cms.new.slug')}
                    hint={
                        type === 'pages'
                            ? t('admin_cms.slug.help')
                            : t('admin_cms.new.slug_hint')
                    }
                    error={errors.slug}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            maxLength={80}
                            autoComplete="off"
                            value={slug}
                            onChange={(event) => setSlug(event.target.value)}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('admin_cms.new.title_bn')}
                    error={errors.titleBn}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            lang="bn"
                            maxLength={200}
                            value={titleBn}
                            onChange={(event) => setTitleBn(event.target.value)}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('admin_cms.new.title_en')}
                    error={errors.titleEn}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            lang="en"
                            maxLength={200}
                            value={titleEn}
                            onChange={(event) => setTitleEn(event.target.value)}
                        />
                    )}
                </FormField>
                <Button type="submit" loading={busy} className="self-start">
                    {t('admin_cms.new.create')}
                </Button>
            </form>
        </Sheet>
    );
}

export default function CmsIndex({
    type,
    entries,
    kinds,
    actions,
}: CmsIndexPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const [creating, setCreating] = useState(false);
    const title = t(`admin_cms.title_${type}`);

    const columns: Column<CmsSlugRow>[] = [
        {
            key: 'bn',
            header: t('common.language.bn'),
            cell: (row) => <LanguageCell cell={row.bn} />,
            priority: 1,
        },
        {
            key: 'en',
            header: t('common.language.en'),
            cell: (row) => <LanguageCell cell={row.en} />,
            priority: 2,
        },
        {
            key: 'slug',
            header: t('admin_cms.column.slug'),
            cell: (row) => (
                <span className="text-mono text-text-secondary">
                    /{row.slug}
                </span>
            ),
            priority: 3,
        },
        {
            key: 'kind',
            header: t('admin_cms.column.kind'),
            cell: (row) => (
                <Badge tone="info">{t(`admin_cms.kind.${row.kind}`)}</Badge>
            ),
            priority: 4,
        },
        ...(type === 'pages'
            ? [
                  {
                      key: 'sort',
                      header: t('admin_cms.order.label'),
                      cell: (row: CmsSlugRow) =>
                          ORDERED_KINDS.includes(row.kind)
                              ? format.number(row.sort)
                              : null,
                      align: 'end' as const,
                      priority: 5,
                  },
              ]
            : []),
    ];

    const filters: FilterDef[] = [
        {
            kind: 'search',
            name: 'q',
            label: t('admin_cms.filter.search'),
        },
        ...(kinds.length > 1
            ? [
                  {
                      kind: 'select' as const,
                      name: 'kind',
                      label: t('admin_cms.filter.kind'),
                      options: kinds.map((item) => ({
                          value: item,
                          label: t(`admin_cms.kind.${item}`),
                      })),
                  },
              ]
            : []),
        {
            kind: 'select',
            name: 'status',
            label: t('admin_cms.filter.status'),
            options: (['draft', 'published'] as const).map((item) => ({
                value: item,
                label: t(`admin_cms.status.${item}`),
            })),
        },
    ];

    const newLabel = t(`admin_cms.new.button_${type}`);

    return (
        <AdminPage
            title={title}
            description={t(`admin_cms.description_${type}`)}
            actions={
                <Button icon={FilePlus2} onClick={() => setCreating(true)}>
                    {newLabel}
                </Button>
            }
        >
            <DataTable
                prop="entries"
                data={entries}
                columns={columns}
                caption={title}
                captionHidden
                getRowId={(row) => `${row.kind}:${row.slug}`}
                filters={filters}
                empty={{
                    title: t(`admin_cms.empty.title_${type}`),
                    message: t(`admin_cms.empty.message_${type}`),
                }}
            />
            {type === 'pages' ? (
                <p className="text-small text-text-secondary">
                    {t('admin_cms.order.help')}
                </p>
            ) : null}
            <NewEntrySheet
                open={creating}
                onOpenChange={setCreating}
                type={type}
                kinds={kinds}
                createUrl={actions.create}
            />
        </AdminPage>
    );
}
