// The card of the health videos on the home page (plan-WP-10 decision 24): an address and two lines of
// words, no cover, so that the weight of the page stays as it is.
import { Link } from '@inertiajs/react';
import { ArrowRight, Play } from 'lucide-react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';

export function VideosEntry({ href }: { href: string }) {
    const { t } = useI18n();

    return (
        <section className="group relative flex items-center gap-5 rounded-xl border border-border-default bg-surface-card p-6 transition-shadow hover:shadow-raised motion-reduce:transition-none max-md:gap-4 max-md:p-4">
            <span className="flex size-14 shrink-0 items-center justify-center rounded-full bg-surface-primary text-text-on-primary">
                <Icon icon={Play} />
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <h2 className="text-h2 break-words text-text-primary">
                    <Link
                        href={href}
                        className="underline-offset-4 group-hover:underline after:absolute after:inset-0"
                    >
                        {t('nav.patient.videos')}
                    </Link>
                </h2>
                <p className="text-body text-text-secondary">
                    {t('site.home.videos_note')}
                </p>
            </div>
            <Icon
                icon={ArrowRight}
                tone="primary"
                className="transition-transform group-hover:translate-x-1 motion-reduce:transition-none"
            />
        </section>
    );
}
