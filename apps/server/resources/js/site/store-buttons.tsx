// "Get the app" (plan-WP-10 decision 18, CR-20): one button for each store. Without an address the button is
// no link and says "Coming soon"; the page never tells why there is none.
import { Smartphone } from 'lucide-react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

const look =
    'inline-flex min-h-14 min-w-44 items-center gap-3 rounded-md px-5 py-2 text-left';

function StoreButton({ name, href }: { name: string; href: string | null }) {
    const { t } = useI18n();

    if (href === null) {
        return (
            <p
                className={cn(
                    look,
                    'border border-current text-text-on-primary',
                )}
            >
                <Icon icon={Smartphone} />
                <span className="flex min-w-0 flex-col">
                    <span className="text-button">{name}</span>{' '}
                    <span className="text-caption-regular">
                        {t('site.home.coming_soon')}
                    </span>
                </span>
            </p>
        );
    }

    return (
        <a
            href={href}
            rel="noopener"
            className={cn(
                look,
                'bg-surface-card text-button text-text-link transition-colors hover:bg-surface-primary-subtle motion-reduce:transition-none',
            )}
        >
            <Icon icon={Smartphone} />
            {name}
        </a>
    );
}

export function StoreButtons({
    android,
    ios,
}: {
    android: string | null;
    ios: string | null;
}) {
    const { t } = useI18n();

    return (
        <div className="flex flex-wrap gap-3 max-sm:flex-col">
            <StoreButton name={t('site.home.app_android')} href={android} />
            <StoreButton name={t('site.home.app_ios')} href={ios} />
        </div>
    );
}
