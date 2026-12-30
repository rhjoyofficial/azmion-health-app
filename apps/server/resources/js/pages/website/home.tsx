// WB-01, the home page (plan-WP-10 decision 18, lead decisions G1 to G6): a fixed order of sections, each
// from data and each absent without it. Nothing here promises a time, a price or a refund.
import { Link } from '@inertiajs/react';
import { ArrowRight, Gift, Video } from 'lucide-react';
import { buttonVariants } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { useBrand } from '@/kit/navigation/brand-logo';
import { cn } from '@/lib/utils';
import { ContentPage } from '@/site/content-page';
import { DoctorStrip } from '@/site/doctor-strip';
import { EmergencyStrip } from '@/site/emergency-strip';
import { MoreLink } from '@/site/more-link';
import { PostCards } from '@/site/post-card';
import { QuestionList } from '@/site/question-list';
import { Band, PAGE_EDGES, Section } from '@/site/section';
import type { BandTone } from '@/site/section';
import { SitePhoto } from '@/site/site-photo';
import { StoreButtons } from '@/site/store-buttons';
import { VideosEntry } from '@/site/videos-entry';
import type { SiteHomePageProps, SiteServiceCard } from '@/types/site-pages';

/**
 * "See a doctor now" is offered only while the instant queue exists (lead decision K6). Until then the
 * server sends nothing, or the patient home as the page contract says: that is no queue.
 */
function queueHref(href: string | null): string | null {
    return href === '/app' ? null : href;
}

function Hero({
    hero,
    actions,
    howItWorksHref,
}: {
    hero: SiteHomePageProps['hero'];
    actions: SiteHomePageProps['actions'];
    howItWorksHref: string | undefined;
}) {
    const { t } = useI18n();
    const brand = useBrand();
    const picture = hero?.picture ?? null;
    const subline = hero === null ? t('nav.footer.tagline') : hero.subline;
    const seeDoctorNow = queueHref(actions.seeDoctorNow);

    return (
        <div
            className={cn(
                PAGE_EDGES,
                'flex items-center gap-16 py-20 max-lg:flex-col max-lg:items-stretch max-lg:gap-6 max-lg:pt-0 max-lg:pb-10',
                picture === null && 'max-lg:pt-10',
            )}
        >
            <div className="flex min-w-0 flex-1 flex-col items-start gap-6 max-md:gap-4">
                <Badge tone="primary" icon={Video} className="px-3 py-1">
                    {t('site.home.badge')}
                </Badge>
                <h1 className="max-w-full text-hero break-words text-text-primary max-xl:text-title max-md:text-display">
                    {hero?.headline ?? brand.name}
                </h1>
                {subline ? (
                    <p className="max-w-prose text-body-l break-words text-text-secondary">
                        {subline}
                    </p>
                ) : null}
                <div className="flex max-w-full flex-wrap gap-4 max-md:w-full max-md:flex-col max-md:gap-3">
                    <Link
                        href={actions.findDoctor}
                        className={cn(buttonVariants(), 'min-h-12 px-6')}
                    >
                        {t('nav.website.find_doctor')}
                    </Link>
                    {seeDoctorNow === null ? null : (
                        <Link
                            href={seeDoctorNow}
                            className={cn(
                                buttonVariants({ variant: 'secondary' }),
                                'min-h-12 px-6 text-text-link',
                            )}
                        >
                            {t('site.home.see_doctor_now')}
                        </Link>
                    )}
                    {howItWorksHref === undefined ? null : (
                        <Link
                            href={howItWorksHref}
                            className={cn(
                                buttonVariants({ variant: 'secondary' }),
                                'min-h-12 px-6 text-text-link',
                            )}
                        >
                            {t('nav.website.how_it_works')}
                        </Link>
                    )}
                </div>
            </div>
            {picture === null ? null : (
                <SitePhoto
                    first
                    picture={picture}
                    alt={picture.alt}
                    sizes="(min-width: 80rem) 35rem, (min-width: 64rem) 45vw, 100vw"
                    className="aspect-[7/6] w-[47%] shrink-0 rounded-xl max-lg:order-first max-lg:-mx-6 max-lg:aspect-[8/5] max-lg:w-auto max-lg:rounded-none max-md:-mx-4"
                />
            )}
        </div>
    );
}

function Steps({ steps }: { steps: readonly string[] }) {
    const format = useFormat();

    return (
        <ol className="grid gap-6 max-md:gap-3 md:grid-cols-3">
            {steps.map((step, index) => (
                <li
                    key={index}
                    className="flex min-w-0 flex-col gap-4 rounded-lg bg-surface-primary-subtle p-8 max-lg:p-5 max-md:flex-row max-md:items-center"
                >
                    <span
                        aria-hidden="true"
                        className="flex size-12 shrink-0 items-center justify-center rounded-full bg-surface-card text-h2 text-text-link tabular-nums"
                    >
                        {format.number(index + 1)}
                    </span>
                    <p className="min-w-0 text-body-l-strong break-words text-text-primary">
                        {step}
                    </p>
                </li>
            ))}
        </ol>
    );
}

function ServiceCards({ items }: { items: readonly SiteServiceCard[] }) {
    return (
        <ul className="grid gap-6 max-md:gap-3 md:grid-cols-3">
            {items.map((service) => (
                <li key={service.href} className="flex min-w-0">
                    <article className="group relative flex w-full min-w-0 flex-col gap-2 rounded-lg border border-border-default bg-surface-card p-6 transition-shadow hover:shadow-raised motion-reduce:transition-none max-md:p-5">
                        <h3 className="text-h2 break-words text-text-primary">
                            <Link
                                href={service.href}
                                className="underline-offset-4 group-hover:underline after:absolute after:inset-0"
                            >
                                {service.title}
                            </Link>
                        </h3>
                        {service.summary ? (
                            <p className="text-body break-words text-text-secondary">
                                {service.summary}
                            </p>
                        ) : null}
                        <Icon
                            icon={ArrowRight}
                            tone="primary"
                            className="mt-auto self-start transition-transform group-hover:translate-x-1 motion-reduce:transition-none"
                        />
                    </article>
                </li>
            ))}
        </ul>
    );
}

function Perks({
    title,
    summary,
    href,
}: NonNullable<SiteHomePageProps['perks']>) {
    const { t } = useI18n();

    return (
        <div className="bg-surface-perk-subtle">
            <section
                className={cn(
                    PAGE_EDGES,
                    'flex items-center gap-6 py-10 max-md:flex-col max-md:items-stretch max-md:gap-4',
                )}
            >
                <Icon icon={Gift} className="size-8 text-text-perk" />
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <h2 className="text-h2 break-words text-text-perk">
                        {title}
                    </h2>
                    {summary ? (
                        <p className="text-body break-words text-text-primary">
                            {summary}
                        </p>
                    ) : null}
                </div>
                <Link
                    href={href}
                    className={cn(
                        buttonVariants({ variant: 'secondary' }),
                        'text-text-link',
                    )}
                >
                    {t('site.home.perks_more')}
                </Link>
            </section>
        </div>
    );
}

function GetTheApp({ apps }: { apps: SiteHomePageProps['apps'] }) {
    const { t } = useI18n();

    return (
        <Band>
            <section className="flex items-center justify-between gap-x-10 gap-y-6 rounded-xl bg-surface-primary px-16 py-12 text-text-on-primary max-lg:flex-col max-lg:items-start max-lg:px-8 max-lg:py-8 max-md:items-stretch max-md:px-5 max-md:py-6">
                <div className="flex min-w-0 flex-col gap-2">
                    <h2 className="text-h1 break-words">
                        {t('site.home.get_app')}
                    </h2>
                    <p className="text-body-l break-words">
                        {t('site.home.app_note')}
                    </p>
                </div>
                <StoreButtons android={apps.android} ios={apps.ios} />
            </section>
        </Band>
    );
}

export default function Home({
    site,
    seo,
    hero,
    actions,
    howItWorks,
    services,
    doctors,
    perks,
    questions,
    videosHref,
    apps,
    posts,
}: SiteHomePageProps) {
    const { t } = useI18n();
    // The ground changes from one section to the next, whichever of them are there.
    const shown = [
        howItWorks && 'how',
        services && 'services',
        doctors.length > 0 && 'doctors',
    ].filter(Boolean);
    const lower = [
        questions && 'questions',
        videosHref && 'videos',
        posts && 'posts',
    ].filter(Boolean);
    const toneOf = (name: string): BandTone =>
        (shown.includes(name) ? shown : lower).indexOf(name) % 2 === 0
            ? 'card'
            : 'page';

    return (
        <ContentPage site={site} seo={seo}>
            <Hero
                hero={hero}
                actions={actions}
                howItWorksHref={howItWorks?.href}
            />
            <EmergencyStrip hospitalsHref={`${site.homeHref}/emergency`} />
            {howItWorks ? (
                <Section
                    tone={toneOf('how')}
                    title={t('nav.website.how_it_works')}
                    more={
                        <MoreLink href={howItWorks.href}>
                            {t('site.home.how_more')}
                        </MoreLink>
                    }
                >
                    <Steps steps={howItWorks.steps} />
                </Section>
            ) : null}
            {services ? (
                <Section
                    tone={toneOf('services')}
                    title={t('site.services.heading')}
                    more={
                        <MoreLink href={services.href}>
                            {t('site.home.services_more')}
                        </MoreLink>
                    }
                >
                    <ServiceCards items={services.items} />
                </Section>
            ) : null}
            {doctors.length > 0 ? (
                <Band
                    tone={toneOf('doctors')}
                    className="flex flex-col gap-10 max-md:gap-5"
                >
                    <DoctorStrip doctors={doctors} />
                    <MoreLink href={actions.findDoctor}>
                        {t('site.home.doctors_more')}
                    </MoreLink>
                </Band>
            ) : null}
            {perks ? <Perks {...perks} /> : null}
            <GetTheApp apps={apps} />
            {questions ? (
                <Section
                    tone={toneOf('questions')}
                    title={t('site.faq.heading')}
                    more={
                        <MoreLink href={questions.href}>
                            {t('site.home.questions_more')}
                        </MoreLink>
                    }
                >
                    <QuestionList questions={questions.items} openFirst />
                </Section>
            ) : null}
            {videosHref ? (
                <Band tone={toneOf('videos')}>
                    <VideosEntry href={videosHref} />
                </Band>
            ) : null}
            {posts ? (
                <Section
                    tone={toneOf('posts')}
                    title={t('site.blog.heading')}
                    more={
                        <MoreLink href={posts.href}>
                            {t('site.home.posts_more')}
                        </MoreLink>
                    }
                >
                    <PostCards posts={posts.items} headingLevel={3} />
                </Section>
            ) : null}
        </ContentPage>
    );
}
