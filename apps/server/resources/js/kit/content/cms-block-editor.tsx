// The CMS block editor (plan-WP-09 decisions 39 and 44): add, edit, move and remove blocks of the
// closed set. No block holds markup: every field is plain text, links are typed as text and the
// server checks and rebuilds them (SafeHref). A picture is uploaded to the URL from the page
// props, re-encoded by the server, and comes back as an image block that needs its alt text.
// Controlled: the page keeps the blocks and gets every change through `onChange`.
// WP-09 step 4: a list edit keeps the spans of every line whose text did not change (F-C4); a
// picture taken back (`url` null) shows words, never a broken picture; the page gets the delete
// link of an upload and may draw its own controls (Delete image) under a picture block (F-C2).
import { ArrowDown, ArrowUp, ImageOff, Plus, Trash2 } from 'lucide-react';
import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Checkbox } from '@/kit/forms/checkbox';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { fieldBox } from '@/kit/forms/field-styles';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import type {
    CmsBlock,
    CmsImageUploadAnswer,
    CmsSpan,
} from '@/types/admin-pages';

type AddableType = Exclude<CmsBlock['type'], 'image'>;

export type CmsImageBlock = Extract<CmsBlock, { type: 'image' }>;

type CmsListBlock = Extract<CmsBlock, { type: 'list' }>;

const ADDABLE: AddableType[] = [
    'heading',
    'paragraph',
    'list',
    'faq',
    'callout',
    'button',
    'divider',
];

function blankBlock(type: AddableType): CmsBlock {
    switch (type) {
        case 'heading':
            return { type, level: 2, text: '' };
        case 'paragraph':
            return { type, spans: [{ text: '' }] };
        case 'list':
            return { type, ordered: false, items: [[{ text: '' }]] };
        case 'faq':
            return { type, question: '', answer: [{ text: '' }] };
        case 'callout':
            return { type, tone: 'info', spans: [{ text: '' }] };
        case 'button':
            return { type, label: '', href: '' };
        case 'divider':
            return { type };
    }
}

function withMark(
    span: CmsSpan,
    mark: 'bold' | 'italic',
    on: boolean,
): CmsSpan {
    const marks = (span.marks ?? []).filter((item) => item !== mark);
    const next = on ? [...marks, mark] : marks;
    const { marks: _old, ...rest } = span;

    return next.length > 0 ? { ...rest, marks: next } : rest;
}

/** The text of one list item, its spans joined (one line of the list field). */
function itemText(item: CmsSpan[]): string {
    return item.map((span) => span.text).join('');
}

function isFormatted(item: CmsSpan[]): boolean {
    return item.some(
        (span) => (span.marks?.length ?? 0) > 0 || Boolean(span.href),
    );
}

/**
 * The lines of the list field back to items (F-C4). A line whose text an old item still has keeps
 * that item's spans (bold, italic, link), also when lines were added or moved around it; a changed
 * line is plain. `removed` is true when a formatted item did not survive.
 */
function editListItems(
    old: CmsSpan[][],
    value: string,
): { items: CmsSpan[][]; removed: boolean } {
    const used = new Set<number>();
    const unused = (at: number, line: string) =>
        !used.has(at) && old[at] !== undefined && itemText(old[at]) === line;
    const items = value.split('\n').map((line, index): CmsSpan[] => {
        const at = unused(index, line)
            ? index
            : old.findIndex((_item, other) => unused(other, line));
        const kept = at >= 0 ? old[at] : undefined;

        if (kept) {
            used.add(at);

            return kept;
        }

        return [{ text: line }];
    });

    return {
        items,
        removed: old.some((item, at) => !used.has(at) && isFormatted(item)),
    };
}

function ListItemsField({
    block,
    onChange,
}: {
    block: CmsListBlock;
    onChange: (block: CmsBlock) => void;
}) {
    const { t } = useI18n();
    const [removed, setRemoved] = useState(false);

    return (
        <div className="flex flex-col gap-3">
            <Checkbox
                label={t('admin_cms.block.numbered')}
                checked={block.ordered}
                onCheckedChange={(on) =>
                    onChange({ ...block, ordered: on === true })
                }
            />
            <FormField
                label={t('admin_cms.block.items')}
                hint={t('admin_cms.block.items_hint')}
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={4}
                        value={block.items.map(itemText).join('\n')}
                        onChange={(event) => {
                            const next = editListItems(
                                block.items,
                                event.target.value,
                            );

                            if (next.removed) {
                                setRemoved(true);
                            }

                            onChange({ ...block, items: next.items });
                        }}
                    />
                )}
            </FormField>
            {removed ? (
                <p role="status" className="text-small text-text-warning">
                    {t('admin_cms.block.items_plain')}
                </p>
            ) : null}
        </div>
    );
}

function SpansField({
    spans,
    onChange,
}: {
    spans: CmsSpan[];
    onChange: (spans: CmsSpan[]) => void;
}) {
    const { t } = useI18n();
    const set = (index: number, span: CmsSpan) =>
        onChange(spans.map((item, at) => (at === index ? span : item)));

    return (
        <div className="flex flex-col gap-3">
            {spans.map((span, index) => (
                <div
                    key={index}
                    className="flex flex-col gap-2 rounded-md border border-border-default p-3"
                >
                    <FormField label={t('admin_cms.block.text')}>
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={2}
                                maxLength={5000}
                                value={span.text}
                                onChange={(event) =>
                                    set(index, {
                                        ...span,
                                        text: event.target.value,
                                    })
                                }
                            />
                        )}
                    </FormField>
                    <div className="flex flex-wrap gap-4">
                        <Checkbox
                            label={t('admin_cms.block.bold')}
                            checked={span.marks?.includes('bold') ?? false}
                            onCheckedChange={(on) =>
                                set(index, withMark(span, 'bold', on === true))
                            }
                        />
                        <Checkbox
                            label={t('admin_cms.block.italic')}
                            checked={span.marks?.includes('italic') ?? false}
                            onCheckedChange={(on) =>
                                set(
                                    index,
                                    withMark(span, 'italic', on === true),
                                )
                            }
                        />
                    </div>
                    <FormField
                        label={t('admin_cms.block.link')}
                        hint={t('admin_cms.block.link_hint')}
                        optional
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                value={span.href ?? ''}
                                onChange={(event) => {
                                    const { href: _old, ...rest } = span;
                                    const href = event.target.value;

                                    set(index, href ? { ...rest, href } : rest);
                                }}
                            />
                        )}
                    </FormField>
                    {spans.length > 1 ? (
                        <Button
                            size="sm"
                            variant="ghost"
                            className="self-start"
                            onClick={() =>
                                onChange(spans.filter((_, at) => at !== index))
                            }
                        >
                            {t('admin_cms.block.remove_part')}
                        </Button>
                    ) : null}
                </div>
            ))}
            <Button
                size="sm"
                variant="secondary"
                icon={Plus}
                className="self-start"
                onClick={() => onChange([...spans, { text: '' }])}
            >
                {t('admin_cms.block.add_part')}
            </Button>
        </div>
    );
}

function BlockFields({
    block,
    onChange,
    imageActions,
}: {
    block: CmsBlock;
    onChange: (block: CmsBlock) => void;
    imageActions?: (block: CmsImageBlock) => ReactNode;
}) {
    const { t } = useI18n();

    switch (block.type) {
        case 'heading':
            return (
                <div className="flex flex-col gap-3">
                    <FormField label={t('admin_cms.block.level')}>
                        {(control) => (
                            <Select
                                {...control}
                                value={String(block.level)}
                                onChange={(event) =>
                                    onChange({
                                        ...block,
                                        level:
                                            event.target.value === '3' ? 3 : 2,
                                    })
                                }
                                options={[
                                    {
                                        value: '2',
                                        label: t('admin_cms.block.level_2'),
                                    },
                                    {
                                        value: '3',
                                        label: t('admin_cms.block.level_3'),
                                    },
                                ]}
                            />
                        )}
                    </FormField>
                    <FormField label={t('admin_cms.block.heading_text')}>
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={5000}
                                value={block.text}
                                onChange={(event) =>
                                    onChange({
                                        ...block,
                                        text: event.target.value,
                                    })
                                }
                            />
                        )}
                    </FormField>
                </div>
            );
        case 'paragraph':
            return (
                <SpansField
                    spans={block.spans}
                    onChange={(spans) => onChange({ ...block, spans })}
                />
            );
        case 'callout':
            return (
                <div className="flex flex-col gap-3">
                    <FormField label={t('admin_cms.block.tone')}>
                        {(control) => (
                            <Select
                                {...control}
                                value={block.tone}
                                onChange={(event) =>
                                    onChange({
                                        ...block,
                                        tone:
                                            event.target.value === 'warning'
                                                ? 'warning'
                                                : 'info',
                                    })
                                }
                                options={[
                                    {
                                        value: 'info',
                                        label: t('admin_cms.block.tone_info'),
                                    },
                                    {
                                        value: 'warning',
                                        label: t(
                                            'admin_cms.block.tone_warning',
                                        ),
                                    },
                                ]}
                            />
                        )}
                    </FormField>
                    <SpansField
                        spans={block.spans}
                        onChange={(spans) => onChange({ ...block, spans })}
                    />
                </div>
            );
        case 'list':
            return <ListItemsField block={block} onChange={onChange} />;
        case 'faq':
            return (
                <div className="flex flex-col gap-3">
                    <FormField label={t('admin_cms.block.question')}>
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={5000}
                                value={block.question}
                                onChange={(event) =>
                                    onChange({
                                        ...block,
                                        question: event.target.value,
                                    })
                                }
                            />
                        )}
                    </FormField>
                    <p className="text-label text-text-primary">
                        {t('admin_cms.block.answer')}
                    </p>
                    <SpansField
                        spans={block.answer}
                        onChange={(answer) => onChange({ ...block, answer })}
                    />
                </div>
            );
        case 'image':
            return (
                <div className="flex flex-col gap-3">
                    {block.url === null ? (
                        <p className="flex items-center gap-3 rounded-md border border-dashed border-border-strong bg-surface-sunken p-4 text-body text-text-secondary">
                            <Icon icon={ImageOff} className="shrink-0" />
                            {t('admin_cms.image.gone_edit')}
                        </p>
                    ) : (
                        <img
                            src={block.url}
                            alt={block.alt}
                            className="h-auto max-h-60 max-w-full self-start rounded-md object-contain"
                        />
                    )}
                    <FormField
                        label={t('admin_cms.block.alt')}
                        hint={
                            block.alt.trim() === ''
                                ? undefined
                                : t('admin_cms.block.alt_hint')
                        }
                        error={
                            block.alt.trim() === ''
                                ? t('admin_cms.block.alt_hint')
                                : undefined
                        }
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={5000}
                                value={block.alt}
                                onChange={(event) =>
                                    onChange({
                                        ...block,
                                        alt: event.target.value,
                                    })
                                }
                            />
                        )}
                    </FormField>
                    <FormField label={t('admin_cms.block.caption')} optional>
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={5000}
                                value={block.caption ?? ''}
                                onChange={(event) =>
                                    onChange({
                                        ...block,
                                        caption: event.target.value || null,
                                    })
                                }
                            />
                        )}
                    </FormField>
                    {imageActions ? imageActions(block) : null}
                </div>
            );
        case 'button':
            return (
                <div className="flex flex-col gap-3">
                    <FormField label={t('admin_cms.block.button_label')}>
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={5000}
                                value={block.label}
                                onChange={(event) =>
                                    onChange({
                                        ...block,
                                        label: event.target.value,
                                    })
                                }
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('admin_cms.block.link')}
                        hint={t('admin_cms.block.link_hint')}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                value={block.href}
                                onChange={(event) =>
                                    onChange({
                                        ...block,
                                        href: event.target.value,
                                    })
                                }
                            />
                        )}
                    </FormField>
                </div>
            );
        case 'divider':
            return (
                <p className="text-small text-text-secondary">
                    {t('admin_cms.block.divider_note')}
                </p>
            );
    }
}

export function CmsBlockEditor({
    blocks,
    onChange,
    uploadUrl,
    disabled = false,
    onImageUploaded,
    imageActions,
}: {
    blocks: CmsBlock[];
    onChange: (blocks: CmsBlock[]) => void;
    /** POST multipart { file }: CmsImageUploadAnswer (decision 44). */
    uploadUrl: string;
    disabled?: boolean;
    /** Gets the delete link the server sent with a new picture (the page keeps it, F-C2). */
    onImageUploaded?: (fileId: string, deleteUrl: string) => void;
    /** The page's own controls under a picture block (Delete image, F-C2). */
    imageActions?: (block: CmsImageBlock) => ReactNode;
}) {
    const { t } = useI18n();
    const pictureId = useId();
    const [toAdd, setToAdd] = useState<AddableType>('paragraph');
    const [uploading, setUploading] = useState(false);
    const [uploadError, setUploadError] = useState<string>();

    const replace = (index: number, block: CmsBlock) =>
        onChange(blocks.map((item, at) => (at === index ? block : item)));
    const move = (index: number, by: -1 | 1) => {
        const target = index + by;

        if (target < 0 || target >= blocks.length) {
            return;
        }

        const next = [...blocks];
        [next[index], next[target]] = [next[target]!, next[index]!];
        onChange(next);
    };

    const upload = async (file: File) => {
        setUploadError(undefined);
        setUploading(true);
        const form = new FormData();
        form.append('file', file);
        const result = await requestJson<CmsImageUploadAnswer>(uploadUrl, {
            body: form,
        });
        setUploading(false);

        if (!result.ok) {
            setUploadError(
                result.errors.file ??
                    result.message ??
                    t('admin_cms.image.failed'),
            );

            return;
        }

        const { fileId, url, deleteUrl } = result.data;

        if (onImageUploaded && typeof deleteUrl === 'string') {
            onImageUploaded(fileId, deleteUrl);
        }

        onChange([
            ...blocks,
            { type: 'image', fileId, url, alt: '', caption: null },
        ]);
    };

    return (
        <div className="flex flex-col gap-4">
            {blocks.map((block, index) => (
                <fieldset
                    key={index}
                    disabled={disabled}
                    className="flex flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-4"
                >
                    <legend className="px-1 text-label text-text-secondary">
                        {t('admin_cms.block.legend', {
                            n: index + 1,
                            type: t(`admin_cms.block.type.${block.type}`),
                        })}
                    </legend>
                    <BlockFields
                        block={block}
                        onChange={(next) => replace(index, next)}
                        imageActions={imageActions}
                    />
                    <div className="flex flex-wrap gap-2">
                        <Button
                            size="sm"
                            variant="secondary"
                            icon={ArrowUp}
                            disabled={index === 0}
                            onClick={() => move(index, -1)}
                        >
                            {t('admin_cms.block.move_up')}
                        </Button>
                        <Button
                            size="sm"
                            variant="secondary"
                            icon={ArrowDown}
                            disabled={index === blocks.length - 1}
                            onClick={() => move(index, 1)}
                        >
                            {t('admin_cms.block.move_down')}
                        </Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            icon={Trash2}
                            onClick={() =>
                                onChange(blocks.filter((_, at) => at !== index))
                            }
                        >
                            {t('admin_cms.block.remove')}
                        </Button>
                    </div>
                </fieldset>
            ))}
            <div className="flex flex-wrap items-end gap-3">
                <FormField
                    label={t('admin_cms.block.to_add')}
                    className="min-w-48"
                    disabled={disabled}
                >
                    {(control) => (
                        <Select
                            {...control}
                            value={toAdd}
                            onChange={(event) =>
                                setToAdd(event.target.value as AddableType)
                            }
                            options={ADDABLE.map((type) => ({
                                value: type,
                                label: t(`admin_cms.block.type.${type}`),
                            }))}
                        />
                    )}
                </FormField>
                <Button
                    variant="secondary"
                    icon={Plus}
                    disabled={disabled}
                    onClick={() => onChange([...blocks, blankBlock(toAdd)])}
                >
                    {t('admin_cms.block.add')}
                </Button>
            </div>
            <div className="flex flex-col gap-1.5">
                <label
                    htmlFor={pictureId}
                    className="text-label text-text-primary"
                >
                    {t('admin_cms.image.label')}
                </label>
                <p
                    id={`${pictureId}-hint`}
                    className="text-small text-text-secondary"
                >
                    {t('admin_cms.image.help')}
                </p>
                <input
                    id={pictureId}
                    type="file"
                    accept="image/png,image/jpeg"
                    disabled={disabled || uploading}
                    aria-describedby={`${pictureId}-hint`}
                    className={cn(fieldBox, 'min-h-touch py-2')}
                    onChange={(event) => {
                        const file = event.target.files?.[0];
                        event.target.value = '';

                        if (file) {
                            void upload(file);
                        }
                    }}
                />
                <FieldError id={`${pictureId}-error`}>{uploadError}</FieldError>
            </div>
        </div>
    );
}
