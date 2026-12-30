// Shared pieces of the five layout demo pages (/dev/ui-kit/layouts/*): the page-state switcher
// (plain links, no Wayfinder helper for /dev, R11) and a filled body.
import { Link } from '@inertiajs/react';
import { useI18n } from '@/kit/i18n/i18n';
import { pageStates } from '@/kit/layouts/page-state';
import type { PageState } from '@/kit/layouts/page-state';
import { cn } from '@/lib/utils';

export type DemoProps = {
    state: string;
    switches: Record<string, string | null>;
};

export function demoState(state: string): PageState {
    return pageStates.find((item) => item === state) ?? 'filled';
}

export function DemoStateLinks({
    layout,
    state,
    switches,
}: {
    layout: string;
    state: PageState;
    switches: Record<string, string | null>;
}) {
    const { t } = useI18n();
    const href = (next: PageState) => {
        const query = new URLSearchParams();

        for (const [key, value] of Object.entries(switches)) {
            if (value) {
                query.set(key, value);
            }
        }

        if (next !== 'filled') {
            query.set('state', next);
        }

        const text = query.toString();

        return `/dev/ui-kit/layouts/${layout}${text ? `?${text}` : ''}`;
    };

    return (
        <nav
            aria-label={t('nav.demo.states')}
            className="mb-6 flex flex-wrap items-center gap-1"
        >
            <Link
                href="/dev/ui-kit"
                className="mr-3 text-label text-text-link underline"
            >
                {t('nav.demo.back')}
            </Link>
            {pageStates.map((item) => (
                <Link
                    key={item}
                    href={href(item)}
                    aria-current={item === state ? 'page' : undefined}
                    className={cn(
                        'rounded-sm px-2.5 py-1 text-label',
                        item === state
                            ? 'bg-surface-primary text-text-on-primary'
                            : 'bg-surface-sunken text-text-primary',
                    )}
                >
                    {t(`nav.demo.state.${item}`)}
                </Link>
            ))}
        </nav>
    );
}

export function DemoCards({ count = 3 }: { count?: number }) {
    const { t } = useI18n();

    return (
        <div className="grid grid-cols-3 gap-4 max-lg:grid-cols-2 max-md:grid-cols-1">
            {Array.from({ length: count }, (_, index) => (
                <section
                    key={index}
                    className="flex flex-col gap-2 rounded-lg bg-surface-card p-5 shadow-card"
                >
                    <h2 className="text-h2 text-text-primary">
                        {t('nav.demo.card', { number: index + 1 })}
                    </h2>
                    <p className="text-body text-text-secondary">
                        {t('nav.demo.filled_body')}
                    </p>
                </section>
            ))}
        </div>
    );
}
