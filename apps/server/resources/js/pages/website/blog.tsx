// WB-07, the health blog (plan-WP-10 decision 22, lead decisions G1 and G6): topics as links, the newest post
// large on the first page of the whole list, then three columns; "older" and "newest" are links.
import { Newspaper } from 'lucide-react';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { ContentPage } from '@/site/content-page';
import { MoreLink } from '@/site/more-link';
import { LeadPost, PostCards } from '@/site/post-card';
import { Band, PageHeader } from '@/site/section';
import { TopicLinks } from '@/site/topic-links';
import type { SiteBlogPageProps } from '@/types/site-pages';

export default function Blog({
    site,
    seo,
    posts,
    topics,
    currentTopic,
    allHref,
    olderHref,
    newestHref,
}: SiteBlogPageProps) {
    const { t } = useI18n();
    const [newest] = posts;
    const lead =
        currentTopic === null && newestHref === null ? newest : undefined;
    const rest = lead ? posts.slice(1) : posts;

    return (
        <ContentPage site={site} seo={seo}>
            <Band className="flex flex-col gap-8 pt-12 max-md:gap-5 max-md:pt-6">
                <PageHeader title={t('site.blog.heading')} />
                <TopicLinks
                    topics={topics}
                    current={currentTopic}
                    allHref={allHref}
                />
                {posts.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={Newspaper}
                        title={t('site.blog.empty_title')}
                        message={t('site.blog.empty_message')}
                    />
                ) : null}
                {lead ? <LeadPost post={lead} /> : null}
                {rest.length > 0 ? (
                    <PostCards posts={rest} headingLevel={2} />
                ) : null}
                {olderHref === null && newestHref === null ? null : (
                    <nav
                        aria-label={t('site.blog.pages_label')}
                        className="flex flex-wrap gap-3"
                    >
                        {newestHref === null ? null : (
                            <MoreLink href={newestHref} back>
                                {t('site.blog.newest')}
                            </MoreLink>
                        )}
                        {olderHref === null ? null : (
                            <MoreLink href={olderHref}>
                                {t('site.blog.older')}
                            </MoreLink>
                        )}
                    </nav>
                )}
            </Band>
        </ContentPage>
    );
}
