// Top bar / Web 50:1211, Kind=Console and Kind=Admin: `WorkTopBar`, beside the sidebar (page title,
// search, a status chip, notifications, the avatar menu). Kind=Website stands in website-top-bar.tsx.
import { Link } from '@inertiajs/react';
import { Bell, Search } from 'lucide-react';
import type { ReactNode } from 'react';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { useIsMobile } from '@/hooks/use-mobile';
import { cn } from '@/lib/utils';
import { SidebarMenuToggle } from './sidebar';

export { WebsiteTopBar } from './website-top-bar';
export type { TopLink } from './website-top-bar';

/** The pill search box of the console and admin top bars: a GET form, server-side results. */
export function TopBarSearch({
    placeholder,
    action,
    name = 'q',
    defaultValue,
    className,
}: {
    placeholder: string;
    /** Where the search goes; the current page when absent. */
    action?: string;
    name?: string;
    defaultValue?: string;
    className?: string;
}) {
    const { t } = useI18n();

    return (
        <form
            role="search"
            aria-label={placeholder}
            action={action}
            method="get"
            className={cn(
                'flex h-10 w-80 items-center gap-2 rounded-full bg-surface-sunken px-3 focus-within:outline-3 focus-within:outline-border-focus max-lg:w-56 max-md:w-full',
                className,
            )}
        >
            <Icon icon={Search} size="sm" tone="default" />
            <label className="sr-only" htmlFor={`top-search-${name}`}>
                {t('common.field.search')}
            </label>
            <input
                id={`top-search-${name}`}
                type="search"
                name={name}
                defaultValue={defaultValue}
                placeholder={placeholder}
                className="min-w-0 flex-1 bg-transparent text-body text-text-primary outline-none placeholder:text-text-muted"
            />
        </form>
    );
}

/**
 * A status chip (Online for calls, Sandbox): a Badge with its icon or dot, never colour alone.
 * Visible at every width: under 768 px the work top bar puts it on its second row (departure 28).
 */
export function StatusChip({
    tone,
    children,
}: {
    tone: Extract<
        BadgeTone,
        'success' | 'warning' | 'danger' | 'info' | 'neutral'
    >;
    children: ReactNode;
}) {
    return (
        <Badge tone={tone}>
            <span
                aria-hidden="true"
                className="size-2 rounded-full bg-current"
            />
            {children}
        </Badge>
    );
}

export function NotificationsButton({
    href,
    count = 0,
}: {
    href: string;
    count?: number;
}) {
    const { t } = useI18n();
    const format = useFormat();
    // The server stops counting at a hundred.
    const isMany = count > 99;
    const shown = isMany ? `${format.number(99)}+` : format.number(count);

    return (
        <Link
            href={href}
            aria-label={
                count === 0
                    ? t('nav.notifications')
                    : isMany
                      ? t('nav.notifications_many', { count: 99 })
                      : t('nav.notifications_unread', { count })
            }
            className="relative inline-flex size-touch shrink-0 items-center justify-center rounded-full text-icon-default hover:bg-surface-sunken"
        >
            <Icon icon={Bell} />
            {count > 0 ? (
                <span
                    aria-hidden="true"
                    className="absolute top-1.5 right-1.5 min-w-4 rounded-full bg-surface-danger px-1 text-center text-small text-text-on-primary"
                >
                    {shown}
                </span>
            ) : null}
        </Link>
    );
}

/**
 * The top bar of the work areas (console, admin, patient web): title as the page's h1, then the
 * slots. Inside a SidebarProvider it shows the drawer menu button under 768 px.
 */
export function WorkTopBar({
    title,
    search,
    status,
    actions,
    withMenuButton = true,
    titleTag: Title = 'h1',
}: {
    title: string;
    /** h1 on a page; p where the bar is a sample inside another page (the gallery). */
    titleTag?: 'h1' | 'p';
    search?: ReactNode;
    status?: ReactNode;
    /** Notifications, account switcher, avatar menu. */
    actions?: ReactNode;
    withMenuButton?: boolean;
}) {
    // Under 768 px the title comes first (owner decision 13 Dec): it takes a full-width line of
    // its own under the menu button and the actions, and the status chip and the search move to a
    // row below it, so a long word ("Applications" at 130 % text) is never cut. Each part renders
    // once, in one place (no doubled id).
    const narrow = useIsMobile();

    return (
        <header className="sticky top-0 z-10 shrink-0 border-b border-border-default bg-surface-card">
            <div className="flex min-h-16 flex-wrap items-center gap-x-4 gap-y-1 px-6 py-2 max-md:gap-x-2 max-md:px-4">
                {withMenuButton ? <SidebarMenuToggle /> : null}
                {/* Two lines, then an ellipsis: the title stays readable at 360 px and 130 % text. */}
                <Title className="line-clamp-2 min-w-0 flex-1 text-h2 text-text-primary max-md:order-last max-md:basis-full">
                    {title}
                </Title>
                {narrow ? null : search}
                {narrow ? null : status}
                {actions ? (
                    <div className="ml-auto flex shrink-0 items-center gap-2">
                        {actions}
                    </div>
                ) : null}
            </div>
            {narrow && (status || search) ? (
                <div className="flex flex-col items-stretch gap-2 px-4 pb-3 [&>*]:self-start [&>form]:self-stretch">
                    {status}
                    {search}
                </div>
            ) : null}
        </header>
    );
}
