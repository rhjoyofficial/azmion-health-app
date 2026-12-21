// The CMS renderer (plan-WP-09 decision 39): the closed block set printed as React text nodes.
// Nothing here turns a string into markup, so text that looks like HTML stays text. The server
// has already checked every href (SafeHref) and every picture (LiveCmsImage); this file only
// prints what it is given. The admin preview and, later, the apps use it. A picture taken back
// comes with `url` null and prints as words, never as a broken picture (WP-09 step 4).
import { ImageOff, Info, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import type { CmsBlock, CmsSpan } from '@/types/admin-pages';

function Span({ span }: { span: CmsSpan }) {
    let node: ReactNode = span.text;

    if (span.marks?.includes('italic')) {
        node = <em>{node}</em>;
    }

    if (span.marks?.includes('bold')) {
        node = <strong>{node}</strong>;
    }

    if (span.href) {
        node = (
            <a
                href={span.href}
                className="text-text-link underline underline-offset-4"
            >
                {node}
            </a>
        );
    }

    return node;
}

function Spans({ spans }: { spans: CmsSpan[] }) {
    return spans.map((span, index) => <Span key={index} span={span} />);
}

/** The place of a picture that was taken back (the server sends `url` null). */
function PictureGone() {
    const { t } = useI18n();

    return (
        <p className="flex items-center gap-3 rounded-md border border-dashed border-border-strong bg-surface-sunken p-4 text-body text-text-secondary">
            <Icon icon={ImageOff} className="shrink-0" />
            {t('admin_cms.image.gone')}
        </p>
    );
}

function Block({ block }: { block: CmsBlock }) {
    switch (block.type) {
        case 'heading':
            return block.level === 2 ? (
                <h2 className="text-h2 text-text-primary">{block.text}</h2>
            ) : (
                <h3 className="text-body-l-strong text-text-primary">
                    {block.text}
                </h3>
            );
        case 'paragraph':
            return (
                <p className="text-body text-text-primary">
                    <Spans spans={block.spans} />
                </p>
            );
        case 'list': {
            const List = block.ordered ? 'ol' : 'ul';

            return (
                <List
                    className={cn(
                        'flex flex-col gap-1 ps-6 text-body text-text-primary',
                        block.ordered ? 'list-decimal' : 'list-disc',
                    )}
                >
                    {block.items.map((item, index) => (
                        <li key={index}>
                            <Spans spans={item} />
                        </li>
                    ))}
                </List>
            );
        }
        case 'faq':
            return (
                <div className="flex flex-col gap-1">
                    <p className="text-body-strong text-text-primary">
                        {block.question}
                    </p>
                    <p className="text-body text-text-secondary">
                        <Spans spans={block.answer} />
                    </p>
                </div>
            );
        case 'callout':
            return (
                <div
                    className={cn(
                        'flex gap-3 rounded-md p-4 text-body text-text-primary',
                        block.tone === 'warning'
                            ? 'bg-surface-warning-subtle'
                            : 'bg-surface-info-subtle',
                    )}
                >
                    <Icon
                        icon={block.tone === 'warning' ? TriangleAlert : Info}
                        className={
                            block.tone === 'warning'
                                ? 'text-text-warning'
                                : 'text-text-info'
                        }
                    />
                    <p>
                        <Spans spans={block.spans} />
                    </p>
                </div>
            );
        case 'image':
            return block.url === null ? (
                <PictureGone />
            ) : (
                <figure className="flex flex-col gap-2">
                    <img
                        src={block.url}
                        alt={block.alt}
                        loading="lazy"
                        className="h-auto max-w-full rounded-md"
                    />
                    {block.caption ? (
                        <figcaption className="text-small text-text-secondary">
                            {block.caption}
                        </figcaption>
                    ) : null}
                </figure>
            );
        case 'button':
            return (
                <a
                    href={block.href}
                    className="inline-flex min-h-touch items-center self-start rounded-md bg-surface-primary px-5 text-button text-text-on-primary"
                >
                    {block.label}
                </a>
            );
        case 'divider':
            return <hr className="border-border-default" />;
    }
}

export function CmsBlocks({
    blocks,
    className,
}: {
    blocks: CmsBlock[];
    className?: string;
}) {
    if (blocks.length === 0) {
        return null;
    }

    return (
        <div className={cn('flex flex-col gap-4', className)}>
            {blocks.map((block, index) => (
                <Block key={index} block={block} />
            ))}
        </div>
    );
}
