// WB-29, the website's own error page (plan-WP-10 decisions 15 and 41, lead decision K7): 404, 429, 500 and 503
// with the words of their own status, a way on, and the emergency line. It never names the address
// that was asked for, so every "no" looks the same.
import { Link } from '@inertiajs/react';
import { CircleAlert, FileQuestion, Hourglass, RefreshCw } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Button, buttonVariants } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { ContentPage } from '@/site/content-page';
import { EmergencyStrip } from '@/site/emergency-strip';
import { Band } from '@/site/section';
import type { SiteErrorPageProps } from '@/types/site-pages';

const icons: Record<SiteErrorPageProps['status'], LucideIcon> = {
    404: FileQuestion,
    429: Hourglass,
    500: CircleAlert,
    503: RefreshCw,
};

export default function SiteError({ site, seo, status }: SiteErrorPageProps) {
    const { t } = useI18n();
    const canTryAgain = status !== 404;

    return (
        <ContentPage site={site} seo={seo}>
            <EmergencyStrip />
            <Band>
                <div className="mx-auto flex max-w-xl flex-col items-center gap-4 text-center">
                    <span className="flex size-20 items-center justify-center rounded-full bg-surface-primary-subtle text-text-link">
                        <Icon icon={icons[status]} className="size-9" />
                    </span>
                    <p className="text-body text-text-secondary">
                        {t('feedback.error_page.code', {
                            code: String(status),
                        })}
                    </p>
                    <h1 className="max-w-full text-title break-words text-text-primary max-md:text-display">
                        {t(`feedback.error_page.${status}.title`)}
                    </h1>
                    <p className="text-body-l text-text-secondary">
                        {t(`feedback.error_page.${status}.message`)}
                    </p>
                    <div className="mt-2 flex flex-wrap justify-center gap-3 max-md:w-full max-md:flex-col">
                        {canTryAgain ? (
                            <Button onClick={() => window.location.reload()}>
                                {t('feedback.error_page.reload')}
                            </Button>
                        ) : (
                            <Link
                                href={site.bookHref}
                                className={buttonVariants()}
                            >
                                {t('nav.website.find_doctor')}
                            </Link>
                        )}
                        <Link
                            href={site.homeHref}
                            className={buttonVariants({ variant: 'secondary' })}
                        >
                            {t('feedback.error_page.home')}
                        </Link>
                    </div>
                </div>
            </Band>
        </ContentPage>
    );
}
