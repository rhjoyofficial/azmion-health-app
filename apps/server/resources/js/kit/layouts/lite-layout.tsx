// LiteLayout (AD-64, plan-WP-06 decision 22): one layout for the partner portal and the health
// worker (spec/01 "PartnerLite, HealthWorkerLite", G8/G9). Phone width first, no sidebar, a small
// menu of at most 6 items: a row under the header on wide screens, a top sheet on a phone.
import { Link, usePage } from '@inertiajs/react';
import { Menu } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { SkipLink } from '@/kit/navigation/bars';
import { BrandLogo } from '@/kit/navigation/brand-logo';
import type { NavNode } from '@/kit/navigation/nav-tree';
import { activePath, visibleNodes } from '@/kit/navigation/nav-tree';
import type { SharedAuth } from '@/types/ui-kit';
import { cn } from '@/lib/utils';
import { LayoutBanners } from './slots';

export const LITE_MENU_MAX = 6;

function LiteLinks({
    nodes,
    active,
    vertical,
    onNavigate,
}: {
    nodes: readonly NavNode[];
    active: string | undefined;
    vertical?: boolean;
    onNavigate?: () => void;
}) {
    const { t } = useI18n();

    return (
        <ul className={cn('flex gap-1', vertical ? 'flex-col' : 'flex-wrap')}>
            {nodes.map((node) => (
                <li key={node.key}>
                    <Link
                        href={node.href ?? '#'}
                        onClick={onNavigate}
                        aria-current={node.key === active ? 'page' : undefined}
                        className="inline-flex min-h-touch w-full items-center rounded-sm px-3 text-body text-text-primary hover:bg-surface-sunken aria-[current=page]:bg-surface-primary-subtle aria-[current=page]:text-label aria-[current=page]:text-text-link"
                    >
                        {t(node.labelKey)}
                    </Link>
                </li>
            ))}
        </ul>
    );
}

export function LiteLayout({
    title,
    subtitle,
    nav,
    activeKey,
    status,
    banner,
    children,
}: {
    /** The page title (the page's h1). */
    title: string;
    /** The signed-in person or partner under the title. */
    subtitle?: string;
    /** Flat list of at most 6 links; more are cut (a lite surface stays small). */
    nav: readonly NavNode[];
    activeKey?: string;
    /** A chip such as Sandbox. */
    status?: ReactNode;
    banner?: ReactNode;
    children: ReactNode;
}) {
    const { t } = useI18n();
    const page = usePage();
    const [open, setOpen] = useState(false);
    const permissions =
        (page.props.auth as Partial<SharedAuth> | undefined)?.permissions ?? [];

    if (import.meta.env.DEV && nav.length > LITE_MENU_MAX) {
        console.error(
            `LiteLayout: at most ${LITE_MENU_MAX} menu items (got ${nav.length}).`,
        );
    }

    const items = visibleNodes(nav, permissions)
        .filter((node) => !node.children)
        .slice(0, LITE_MENU_MAX);
    const active = activePath(items, page.url, activeKey)[0];

    return (
        <div className="flex min-h-svh flex-col bg-surface-page">
            <SkipLink />
            <header className="border-b border-border-default bg-surface-card">
                <div className="mx-auto flex max-w-3xl flex-wrap items-center gap-3 px-4 py-3">
                    <BrandLogo markOnly size="md" />
                    <div className="flex min-w-0 flex-1 flex-col">
                        <h1 className="line-clamp-2 text-h2 break-words text-text-primary">
                            {title}
                        </h1>
                        {subtitle ? (
                            <p className="truncate text-caption-regular text-text-secondary">
                                {subtitle}
                            </p>
                        ) : null}
                    </div>
                    {/* Under 768 px the status gets its own row, so the title keeps the width (departure 28). */}
                    {status ? (
                        <div className="flex max-md:order-last max-md:basis-full">
                            {status}
                        </div>
                    ) : null}
                    {items.length > 0 ? (
                        <button
                            type="button"
                            aria-label={t('nav.menu.open')}
                            aria-expanded={open}
                            onClick={() => setOpen(true)}
                            className="inline-flex size-touch shrink-0 items-center justify-center rounded-sm bg-surface-primary-subtle text-text-link md:hidden"
                        >
                            <Icon icon={Menu} />
                        </button>
                    ) : null}
                </div>
                {items.length > 0 ? (
                    <nav
                        aria-label={t('nav.menu.label')}
                        className="mx-auto max-w-3xl px-2 pb-2 max-md:hidden"
                    >
                        <LiteLinks nodes={items} active={active} />
                    </nav>
                ) : null}
            </header>
            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent
                    side="top"
                    aria-describedby={undefined}
                    closeLabel={t('nav.menu.close')}
                    className="bg-surface-card p-4 pt-14"
                >
                    <SheetTitle className="sr-only">
                        {t('nav.menu.label')}
                    </SheetTitle>
                    <nav aria-label={t('nav.menu.label')}>
                        <LiteLinks
                            nodes={items}
                            active={active}
                            vertical
                            onNavigate={() => setOpen(false)}
                        />
                    </nav>
                </SheetContent>
            </Sheet>
            <LayoutBanners>{banner}</LayoutBanners>
            <main
                id="main"
                tabIndex={-1}
                className="mx-auto w-full max-w-md flex-1 p-4 outline-none"
            >
                {children}
            </main>
        </div>
    );
}
