// WB-03, WB-10 and every other page of the CMS (plan-WP-10 decision 17): title, lead sentence, blocks. On "for
// doctors" the sign-up of doctors stands under the title, once its page exists (decision 29).
import { Link } from '@inertiajs/react';
import { buttonVariants } from '@/kit/actions/button';
import { ContentBlocks } from '@/kit/content/content-blocks';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { ContentPage } from '@/site/content-page';
import { Band, PageHeader } from '@/site/section';
import type { SiteCmsPageProps } from '@/types/site-pages';

export default function CmsPage({
    site,
    seo,
    title,
    summary,
    blocks,
    doctorSignUpHref,
}: SiteCmsPageProps) {
    const { t } = useI18n();

    return (
        <ContentPage site={site} seo={seo}>
            <Band className="pt-12 pb-10 max-md:pt-6 max-md:pb-6">
                <div className="mx-auto max-w-[50rem]">
                    <PageHeader title={title} summary={summary}>
                        {doctorSignUpHref === null ? null : (
                            <Link
                                href={doctorSignUpHref}
                                className={cn(buttonVariants(), 'mt-3')}
                            >
                                {t('site.page.doctor_sign_up')}
                            </Link>
                        )}
                    </PageHeader>
                </div>
            </Band>
            {blocks.length > 0 ? (
                <Band tone="card" className="py-12 max-md:py-8">
                    <ContentBlocks
                        className="mx-auto max-w-[50rem]"
                        look="reading"
                        blocks={blocks}
                        goneText={t('site.common.picture_gone')}
                        imageSizes="(min-width: 54rem) 50rem, 100vw"
                    />
                </Band>
            ) : null}
        </ContentPage>
    );
}
