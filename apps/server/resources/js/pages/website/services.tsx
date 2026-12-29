// WB-02, the services (plan-WP-10 decision 20): the intro of the CMS, then every service as a section with an
// anchor, photo and text side by side. No price and no order button: those are WP-22's.
import { Link } from '@inertiajs/react';
import { Stethoscope } from 'lucide-react';
import { buttonVariants } from '@/kit/actions/button';
import { ContentBlocks } from '@/kit/content/content-blocks';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import { ContentPage } from '@/site/content-page';
import { Band, PageHeader } from '@/site/section';
import { SitePhoto } from '@/site/site-photo';
import type {
    SiteBlock,
    SiteImageBlock,
    SiteServicesPageProps,
} from '@/types/site-pages';

type Service = SiteServicesPageProps['services'][number];

const isPhoto = (block: SiteBlock): block is SiteImageBlock & { url: string } =>
    block.type === 'image' && block.url !== null && block.caption === null;

/** The first photo of a service stands beside its words; every other block keeps its place. */
function ServiceSection({
    service,
    index,
}: {
    service: Service;
    index: number;
}) {
    const { t } = useI18n();
    const photoAt = service.blocks.findIndex(isPhoto);
    const photo = service.blocks.find(isPhoto);
    const blocks = service.blocks.filter((_, place) => place !== photoAt);

    return (
        <section
            id={service.slug}
            className={cn(
                'flex scroll-mt-16 items-center gap-16 max-lg:flex-col max-lg:items-stretch max-lg:gap-5',
                photo && index % 2 === 1 && 'lg:flex-row-reverse',
            )}
        >
            {photo ? (
                <SitePhoto
                    picture={photo}
                    alt={photo.alt}
                    sizes="(min-width: 80rem) 32rem, (min-width: 64rem) 45vw, 100vw"
                    className="aspect-[1.62] w-[44%] shrink-0 rounded-xl max-lg:w-full"
                />
            ) : null}
            <div className="flex min-w-0 flex-1 flex-col gap-4">
                <h2 className="text-h1 break-words text-text-primary">
                    {service.title}
                </h2>
                {service.summary ? (
                    <p className="text-body-l break-words text-text-secondary">
                        {service.summary}
                    </p>
                ) : null}
                <ContentBlocks
                    blocks={blocks}
                    headingLevel={3}
                    goneText={t('site.common.picture_gone')}
                    imageSizes="(min-width: 64rem) 50vw, 100vw"
                />
            </div>
        </section>
    );
}

export default function Services({
    site,
    seo,
    intro,
    services,
}: SiteServicesPageProps) {
    const { t } = useI18n();

    return (
        <ContentPage site={site} seo={seo}>
            <Band className="flex flex-col gap-6 pt-12 pb-12 max-md:pt-6 max-md:pb-6">
                <PageHeader
                    title={intro?.title ?? t('site.services.heading')}
                    summary={intro?.summary}
                />
                <ContentBlocks
                    className="max-w-3xl"
                    look="reading"
                    blocks={intro?.blocks ?? []}
                    goneText={t('site.common.picture_gone')}
                    imageSizes="(min-width: 50rem) 48rem, 100vw"
                />
            </Band>
            {services.map((service, index) => (
                <Band
                    key={service.slug}
                    tone={index % 2 === 0 ? 'card' : 'page'}
                    className="py-12 max-md:py-8"
                >
                    <ServiceSection service={service} index={index} />
                </Band>
            ))}
            {services.length === 0 ? (
                <Band tone="card">
                    <StateBlock
                        kind="empty"
                        icon={Stethoscope}
                        title={t('site.services.empty_title')}
                        message={t('site.services.empty_message')}
                        action={
                            <Link
                                href={site.bookHref}
                                className={buttonVariants()}
                            >
                                {t('nav.website.find_doctor')}
                            </Link>
                        }
                    />
                </Band>
            ) : null}
        </ContentPage>
    );
}
