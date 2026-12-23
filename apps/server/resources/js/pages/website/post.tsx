// WB-08, one post of the health blog (plan-WP-10 decision 22): the topics above the title, the day, the brand
// as the publisher, never a person; the text; then the health note with the emergency line.
import { ContentBlocks } from '@/kit/content/content-blocks';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { useBrand } from '@/kit/navigation/brand-logo';
import { ContentPage } from '@/site/content-page';
import { HealthNote } from '@/site/health-note';
import { Band } from '@/site/section';
import { ShareButton } from '@/site/share-button';
import { TopicLinks } from '@/site/topic-links';
import type { SitePostPageProps } from '@/types/site-pages';

export default function Post({
    site,
    seo,
    title,
    publishedOn,
    topics,
    blocks,
    healthNote,
}: SitePostPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const brand = useBrand();

    return (
        <ContentPage site={site} seo={seo}>
            <Band className="pt-12 max-md:pt-6">
                <article className="mx-auto flex max-w-[50rem] flex-col gap-6 max-md:gap-5">
                    <header className="flex flex-col gap-4">
                        <TopicLinks topics={topics} />
                        <h1 className="text-title break-words text-text-primary max-md:text-display">
                            {title}
                        </h1>
                        <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-1">
                            <p className="flex flex-wrap gap-x-4 text-body text-text-secondary">
                                <time dateTime={publishedOn}>
                                    {t('site.blog.published_on', {
                                        date: format.date(publishedOn),
                                    })}
                                </time>
                                <span>
                                    {t('site.blog.published_by', {
                                        brand: brand.name,
                                    })}
                                </span>
                            </p>
                            {seo.canonical === null ? null : (
                                <ShareButton
                                    url={seo.canonical}
                                    title={title}
                                />
                            )}
                        </div>
                    </header>
                    <ContentBlocks
                        look="reading"
                        blocks={blocks}
                        goneText={t('site.common.picture_gone')}
                        imageSizes="(min-width: 54rem) 50rem, 100vw"
                    />
                    <HealthNote note={healthNote} />
                </article>
            </Band>
        </ContentPage>
    );
}
