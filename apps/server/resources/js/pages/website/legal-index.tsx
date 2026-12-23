// The list of the legal texts (plan-WP-10 decision 23): the pages of the CMS, and the texts a patient
// agrees to. A group with nothing in it is not shown.
import { Link } from '@inertiajs/react';
import { ChevronRight, FileText } from 'lucide-react';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { ContentPage } from '@/site/content-page';
import { MoreLink } from '@/site/more-link';
import { Band, PageHeader } from '@/site/section';
import type { SiteLegalIndexPageProps } from '@/types/site-pages';

export default function LegalIndex({
    site,
    seo,
    pages,
    consent,
}: SiteLegalIndexPageProps) {
    const { t } = useI18n();

    return (
        <ContentPage site={site} seo={seo}>
            <Band className="flex flex-col gap-10 pt-12 max-md:gap-6 max-md:pt-6">
                <PageHeader title={t('site.legal.heading')} />
                {pages.length === 0 && consent === null ? (
                    <StateBlock
                        kind="empty"
                        icon={FileText}
                        title={t('site.legal.empty_title')}
                    />
                ) : (
                    <div className="grid items-start gap-6 lg:grid-cols-2">
                        {pages.length > 0 ? (
                            <section className="flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-md:p-4">
                                <h2 className="text-h2 text-text-primary">
                                    {t('site.legal.pages_heading')}
                                </h2>
                                <ul className="flex flex-col divide-y divide-border-default">
                                    {pages.map((page) => (
                                        <li key={page.href}>
                                            <Link
                                                href={page.href}
                                                className="flex min-h-14 items-center gap-3 py-2 text-body-l text-text-link underline-offset-4 hover:underline"
                                            >
                                                <Icon
                                                    icon={FileText}
                                                    tone="primary"
                                                />
                                                <span className="min-w-0 flex-1 break-words">
                                                    {page.title}
                                                </span>
                                                <Icon icon={ChevronRight} />
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        ) : null}
                        {consent ? (
                            <section className="flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-md:p-4">
                                <h2 className="text-h2 text-text-primary">
                                    {t('site.legal.consent_heading')}
                                </h2>
                                <p className="text-body text-text-secondary">
                                    {t('site.legal.consent_intro')}
                                </p>
                                <ul className="flex list-disc flex-col gap-2 ps-6 text-body-l text-text-primary">
                                    {consent.titles.map((title, index) => (
                                        <li key={index} className="break-words">
                                            {title}
                                        </li>
                                    ))}
                                </ul>
                                <MoreLink href={consent.href}>
                                    {t('site.legal.consent_open')}
                                </MoreLink>
                            </section>
                        ) : null}
                    </div>
                )}
            </Band>
        </ContentPage>
    );
}
