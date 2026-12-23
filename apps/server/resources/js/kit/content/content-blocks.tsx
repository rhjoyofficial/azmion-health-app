// The renderer of CMS content (plan-WP-09 decision 39): the closed block set printed as React text nodes.
// Nothing here turns a string into markup, so text that looks like HTML stays text. The server
// has already checked every href (SafeHref) and every picture (LiveCmsImage); a link is checked once
// more before it is printed, and a refused one stays plain text (plan-WP-10 decision 40). A picture
// taken back comes with `url` null and prints as the caller's words, never as a broken picture: this
// file names no word of the admin, because the public website loads none (lead decision K5). The
// admin preview goes through cms-blocks.tsx, which brings its own.
import { ImageOff, Info, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import type { CmsBlock, CmsSpan } from '@/types/admin-pages';
import type { SiteBlock, SitePictureCopy } from '@/types/site-pages';
import { safeHref } from './safe-href';

/** A stored block of the admin or a block of the website: a picture differs, the rest is the same. */
export type ContentBlock = CmsBlock | SiteBlock;

type ImageBlock = Extract<ContentBlock, { type: 'image' }>;

export type ContentBlocksProps = {
    blocks: readonly ContentBlock[];
    /** `reading`: the larger text and pictures of a public page that is read from top to bottom. */
    look?: 'compact' | 'reading';
    /** The level a "level 2" heading gets: 3 where the blocks stand under a heading of the page. */
    headingLevel?: 2 | 3;
    /** The id of the heading at this place in the list, for a link to it on the same page. */
    headingId?: (index: number) => string | undefined;
    /** The words in the place of a picture that was taken back. */
    goneText: string;
    /** The `sizes` of the pictures: how wide a picture is drawn. */
    imageSizes?: string;
    className?: string;
};

function Span({ span }: { span: CmsSpan }) {
    let node: ReactNode = span.text;
    const href = safeHref(span.href);

    if (span.marks?.includes('italic')) {
        node = <em>{node}</em>;
    }

    if (span.marks?.includes('bold')) {
        node = <strong>{node}</strong>;
    }

    if (href) {
        node = (
            <a
                href={href}
                className="text-text-link underline underline-offset-4"
            >
                {node}
            </a>
        );
    }

    return node;
}

/** A run of text with its marks, for example the answer of a question. */
export function Spans({ spans }: { spans: readonly CmsSpan[] }) {
    return spans.map((span, index) => <Span key={index} span={span} />);
}

/** The value of `srcset`, or undefined when there are no copies to choose from. */
export function srcSetOf(
    copies: readonly SitePictureCopy[],
): string | undefined {
    return copies.length === 0
        ? undefined
        : copies.map((copy) => `${copy.url} ${copy.width}w`).join(', ');
}

/** The place of a picture that is not shown: it was taken back, or it is too heavy for low data. */
function NoPicture({ children }: { children: ReactNode }) {
    return (
        <p className="flex items-center gap-3 rounded-md border border-dashed border-border-strong bg-surface-sunken p-4 text-body text-text-secondary">
            <Icon icon={ImageOff} className="shrink-0" />
            <span className="min-w-0 break-words">{children}</span>
        </p>
    );
}

function Picture({
    block,
    look,
    goneText,
    sizes,
}: {
    block: ImageBlock;
    look: 'compact' | 'reading';
    goneText: string;
    sizes?: string;
}) {
    const lowData = 'missing' in block && block.missing === 'low_data';

    if (block.url === null && !lowData) {
        return <NoPicture>{goneText}</NoPicture>;
    }

    const onSite = 'copies' in block;
    const srcSet = onSite ? srcSetOf(block.copies) : undefined;
    const size =
        onSite && block.width && block.height
            ? { width: block.width, height: block.height }
            : undefined;

    return (
        <figure className="flex flex-col gap-2">
            {block.url === null ? (
                <NoPicture>{block.alt}</NoPicture>
            ) : (
                <img
                    {...size}
                    src={block.url}
                    srcSet={srcSet}
                    sizes={srcSet ? sizes : undefined}
                    alt={block.alt}
                    loading="lazy"
                    decoding="async"
                    className={cn(
                        // Width and height give the browser the shape, so it keeps the place and the text does not
                        // jump; the classes keep the picture within the screen. A picture of the website whose size
                        // is not known yet gets a box of 3 to 2 and stands whole inside it.
                        onSite && !size
                            ? 'aspect-3/2 w-full bg-surface-sunken object-contain'
                            : 'h-auto max-w-full',
                        look === 'reading' ? 'rounded-xl' : 'rounded-md',
                    )}
                />
            )}
            {block.caption ? (
                <figcaption
                    className={cn(
                        'text-text-secondary',
                        look === 'reading'
                            ? 'text-caption-regular'
                            : 'text-small',
                    )}
                >
                    {block.caption}
                </figcaption>
            ) : null}
        </figure>
    );
}

function Block({
    block,
    index,
    look = 'compact',
    headingLevel = 2,
    headingId,
    goneText,
    imageSizes,
}: Omit<ContentBlocksProps, 'blocks' | 'className'> & {
    block: ContentBlock;
    index: number;
}) {
    const reading = look === 'reading';
    const text = reading ? 'text-body-l' : 'text-body';

    switch (block.type) {
        case 'heading': {
            const upper = block.level === 2;
            const Heading = `h${headingLevel + (upper ? 0 : 1)}` as
                | 'h2'
                | 'h3'
                | 'h4';

            return (
                <Heading
                    id={headingId?.(index)}
                    className={cn(
                        'break-words text-text-primary',
                        upper ? 'text-h2' : 'text-body-l-strong',
                        reading && 'mt-3 scroll-mt-20 first:mt-0',
                    )}
                >
                    {block.text}
                </Heading>
            );
        }
        case 'paragraph':
            return (
                <p className={cn('break-words text-text-primary', text)}>
                    <Spans spans={block.spans} />
                </p>
            );
        case 'list': {
            const List = block.ordered ? 'ol' : 'ul';

            return (
                <List
                    className={cn(
                        'flex flex-col ps-6 break-words text-text-primary',
                        text,
                        reading ? 'gap-2' : 'gap-1',
                        block.ordered ? 'list-decimal' : 'list-disc',
                    )}
                >
                    {block.items.map((item, place) => (
                        <li key={place}>
                            <Spans spans={item} />
                        </li>
                    ))}
                </List>
            );
        }
        case 'faq':
            return (
                <div className="flex flex-col gap-1">
                    <p
                        className={cn(
                            'text-text-primary',
                            reading ? 'text-body-l-strong' : 'text-body-strong',
                        )}
                    >
                        {block.question}
                    </p>
                    <p className={cn('text-text-secondary', text)}>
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
                    <p className="min-w-0 break-words">
                        <Spans spans={block.spans} />
                    </p>
                </div>
            );
        case 'image':
            return (
                <Picture
                    block={block}
                    look={look}
                    goneText={goneText}
                    sizes={imageSizes}
                />
            );
        case 'button': {
            const href = safeHref(block.href);

            return href ? (
                <a
                    href={href}
                    className="inline-flex min-h-touch max-w-full items-center self-start rounded-md bg-surface-primary px-5 text-button text-text-on-primary transition-colors hover:bg-surface-primary-hover motion-reduce:transition-none"
                >
                    {block.label}
                </a>
            ) : (
                <p className={cn('text-text-primary', text)}>{block.label}</p>
            );
        }
        case 'divider':
            return <hr className="border-border-default" />;
    }
}

export function ContentBlocks({
    blocks,
    className,
    ...options
}: ContentBlocksProps) {
    if (blocks.length === 0) {
        return null;
    }

    return (
        <div
            className={cn(
                'flex flex-col',
                options.look === 'reading' ? 'gap-5' : 'gap-4',
                className,
            )}
        >
            {blocks.map((block, index) => (
                <Block key={index} block={block} index={index} {...options} />
            ))}
        </div>
    );
}
