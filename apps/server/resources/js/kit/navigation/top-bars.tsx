// Top bar / Web 50:1211: Kind=Console and Kind=Admin (`WorkTopBar`, beside the sidebar: page title,
// search, a status chip, notifications, the avatar menu) and Kind=Website (`WebsiteTopBar`: logo,
// five links, language, Sign in, Book a doctor; under 768 px the links move into a top sheet).
import { Link, usePage } from '@inertiajs/react';
import { Bell, Menu, Search } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { buttonVariants } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { useIsMobile } from '@/hooks/use-mobile';
import { cn } from '@/lib/utils';
import { BrandLogo } from './brand-logo';
import { LanguageToggle, LargeTextToggle, LowDataToggle } from './preferences';
import type { LanguageHrefs } from './preferences';
import { SidebarMenuToggle } from './sidebar';

export type TopLink = { href: string; labelKey: string };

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

    return (
        <Link
            href={href}
            aria-label={
                count > 0
                    ? t('nav.notifications_unread', { count })
                    : t('nav.notifications')
            }
            className="relative inline-flex size-touch shrink-0 items-center justify-center rounded-full text-icon-default hover:bg-surface-sunken"
        >
            <Icon icon={Bell} />
            {count > 0 ? (
                <span
                    aria-hidden="true"
                    className="absolute top-1.5 right-1.5 min-w-4 rounded-full bg-surface-danger px-1 text-center text-small text-text-on-primary"
                >
                    {format.number(count)}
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

function TopLinks({
    links,
    className,
    onNavigate,
}: {
    links: readonly TopLink[];
    className?: string;
    onNavigate?: () => void;
}) {
    const { t } = useI18n();
    const { url } = usePage();
    const path = new URL(url, 'http://dorodi.local').pathname;

    return (
        <ul className={className}>
            {links.map((link) => (
                <li key={link.href}>
                    <Link
                        href={link.href}
                        onClick={onNavigate}
                        aria-current={path === link.href ? 'page' : undefined}
                        className="inline-flex min-h-touch items-center rounded-sm px-1 text-body-strong text-text-primary underline-offset-8 hover:underline aria-[current=page]:text-text-link aria-[current=page]:underline"
                    >
                        {t(link.labelKey)}
                    </Link>
                </li>
            ))}
        </ul>
    );
}

export function WebsiteTopBar({
    links,
    homeHref = '/',
    signInHref,
    bookHref,
    languageHrefs,
}: {
    links: readonly TopLink[];
    homeHref?: string;
    signInHref?: string;
    bookHref?: string;
    /** Set on the public website: the language switch is links, not a POST. */
    languageHrefs?: LanguageHrefs;
}) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    const signIn = signInHref ? (
        <Link
            href={signInHref}
            className={buttonVariants({ variant: 'ghost', size: 'sm' })}
        >
            {t('nav.website.sign_in')}
        </Link>
    ) : null;
    const book = bookHref ? (
        <Link
            href={bookHref}
            className={buttonVariants({ variant: 'primary', size: 'sm' })}
        >
            {t('nav.website.book')}
        </Link>
    ) : null;

    return (
        // The words of the menu need more room with every page that goes live, in English and with
        // large text. So the bar asks for its own width in rem (@7xl = 80rem: 1280 px, and 1664 px
        // with 130 % text), and shows the menu button below it.
        <header className="@container sticky top-0 z-10 border-b border-border-default bg-surface-card">
            <div className="mx-auto flex h-16 max-w-[90rem] items-center gap-4 px-20 max-xl:px-6 max-md:px-4">
                <Link href={homeHref} className="rounded-sm">
                    <BrandLogo size="md" />
                </Link>
                <nav
                    aria-label={t('nav.website.label')}
                    className="hidden flex-1 justify-center @7xl:flex"
                >
                    <TopLinks
                        links={links}
                        className="flex items-center gap-3 text-center @min-[90rem]:gap-8"
                    />
                </nav>
                <div className="hidden shrink-0 items-center gap-2 @7xl:flex">
                    <LowDataToggle />
                    <LanguageToggle variant="link" hrefs={languageHrefs} />
                    {signIn}
                    {book}
                </div>
                <div className="flex flex-1 justify-end @7xl:hidden">
                    <button
                        type="button"
                        aria-label={t('nav.menu.open')}
                        aria-expanded={open}
                        onClick={() => setOpen(true)}
                        className="inline-flex size-touch items-center justify-center rounded-sm bg-surface-primary-subtle text-text-link"
                    >
                        <Icon icon={Menu} />
                    </button>
                </div>
            </div>
            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent
                    side="top"
                    aria-describedby={undefined}
                    closeLabel={t('nav.menu.close')}
                    className="gap-2 bg-surface-card p-4 pt-14"
                >
                    <SheetTitle className="sr-only">
                        {t('nav.menu.label')}
                    </SheetTitle>
                    <nav aria-label={t('nav.website.label')}>
                        <TopLinks
                            links={links}
                            onNavigate={() => setOpen(false)}
                            className="flex flex-col"
                        />
                    </nav>
                    <div className="flex flex-wrap items-center gap-2 border-t border-border-default pt-3">
                        <LanguageToggle variant="link" hrefs={languageHrefs} />
                        <LowDataToggle />
                        <LargeTextToggle />
                        {signIn}
                        {book}
                    </div>
                </SheetContent>
            </Sheet>
        </header>
    );
}
