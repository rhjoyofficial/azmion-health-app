// WB-09, one legal text (plan-WP-10 decision 23): the draft mark and its line while a lawyer has not approved
// it, on paper too; the parts of a long text as links; print.
import { ContentBlocks } from '@/kit/content/content-blocks';
import { DraftMark } from '@/kit/display/draft-mark';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { ContentPage } from '@/site/content-page';
import { LegalSheet } from '@/site/legal-sheet';
import { PrintButton } from '@/site/print-button';
import { Band, PAGE_EDGES } from '@/site/section';
import type { SiteLegalPageProps } from '@/types/site-pages';

const partId = (index: number) => `part-${index + 1}`;

export default function LegalPage({
    site,
    seo,
    title,
    isDraft,
    blocks,
}: SiteLegalPageProps) {
    const { t } = useI18n();
    const parts = blocks.flatMap((block, index) =>
        block.type === 'heading' && block.level === 2
            ? [{ id: partId(index), text: block.text }]
            : [],
    );
    const hasParts = parts.length > 1;

    return (
        <ContentPage site={site} seo={seo}>
            <LegalSheet isDraft={isDraft} draftLineClassName={PAGE_EDGES}>
                <Band className="pt-12 max-md:pt-6">
                    <article
                        className={cn(
                            'gap-x-12 gap-y-6',
                            hasParts
                                ? 'grid lg:grid-cols-[18.75rem_minmax(0,1fr)] lg:grid-rows-[auto_1fr]'
                                : 'mx-auto flex max-w-[53rem] flex-col',
                        )}
                    >
                        <header
                            className={cn(
                                'flex min-w-0 flex-wrap items-center justify-between gap-x-6 gap-y-3',
                                hasParts && 'lg:col-start-2',
                            )}
                        >
                            <div className="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-2">
                                <h1 className="max-w-full text-title break-words text-text-primary max-md:text-display">
                                    {title}
                                </h1>
                                {isDraft ? <DraftMark /> : null}
                            </div>
                            <PrintButton />
                        </header>
                        {hasParts ? (
                            <nav
                                aria-labelledby="on-this-page"
                                data-print="hide"
                                className="min-w-0 self-start rounded-lg border border-border-default bg-surface-card p-5 lg:sticky lg:top-24 lg:col-start-1 lg:row-span-2 lg:row-start-1"
                            >
                                <h2
                                    id="on-this-page"
                                    className="text-label text-text-secondary"
                                >
                                    {t('site.legal.on_this_page')}
                                </h2>
                                <ul className="mt-1 flex flex-col">
                                    {parts.map((part) => (
                                        <li key={part.id}>
                                            <a
                                                href={`#${part.id}`}
                                                className="flex min-h-touch items-center text-body break-words text-text-primary underline-offset-4 hover:text-text-link hover:underline"
                                            >
                                                {part.text}
                                            </a>
                                        </li>
                                    ))}
                                </ul>
                            </nav>
                        ) : null}
                        <ContentBlocks
                            look="reading"
                            blocks={blocks}
                            headingId={partId}
                            className={cn(
                                'min-w-0',
                                hasParts && 'lg:col-start-2',
                            )}
                            goneText={t('site.common.picture_gone')}
                            imageSizes="(min-width: 64rem) 53rem, 100vw"
                        />
                    </article>
                </Band>
            </LegalSheet>
        </ContentPage>
    );
}
