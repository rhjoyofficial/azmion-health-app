// The topics of the health blog (plan-WP-10 decision 22, lead decision G6): links with the look of the kit's
// FilterChip. They are links, not buttons: each opens a list that has an address of its own.
import { Link } from '@inertiajs/react';
import { Check } from 'lucide-react';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import type { SiteTopic } from '@/types/site-pages';

function TopicLink({
    href,
    current,
    children,
}: {
    href: string;
    current: boolean;
    children: string;
}) {
    return (
        <Link
            href={href}
            aria-current={current ? 'page' : undefined}
            className={cn(
                'inline-flex min-h-touch max-w-full items-center gap-1.5 rounded-full border px-4 text-label transition-colors motion-reduce:transition-none',
                current
                    ? 'border-surface-primary bg-surface-primary-subtle text-text-link'
                    : 'border-border-strong bg-surface-card text-text-primary hover:bg-surface-sunken',
            )}
        >
            {current ? <Icon icon={Check} size="sm" /> : null}
            <span className="min-w-0 truncate">{children}</span>
        </Link>
    );
}

export function TopicLinks({
    topics,
    current = null,
    allHref,
    className,
}: {
    topics: readonly SiteTopic[];
    /** The slug of the topic the list shows. */
    current?: string | null;
    /** The list of every topic; left out on a post, where the topics are not a choice. */
    allHref?: string;
    className?: string;
}) {
    const { t } = useI18n();

    if (topics.length === 0) {
        return null;
    }

    return (
        <nav aria-label={t('site.blog.topics_label')} className={className}>
            <ul className="flex flex-wrap gap-2">
                {allHref === undefined ? null : (
                    <li className="max-w-full">
                        <TopicLink href={allHref} current={current === null}>
                            {t('site.blog.all')}
                        </TopicLink>
                    </li>
                )}
                {topics.map((topic) => (
                    <li key={topic.slug} className="max-w-full">
                        <TopicLink
                            href={topic.href}
                            current={topic.slug === current}
                        >
                            {topic.name}
                        </TopicLink>
                    </li>
                ))}
            </ul>
        </nav>
    );
}
