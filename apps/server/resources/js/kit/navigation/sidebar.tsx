// Sidebar (multi-level) 163:3225, CR-15 (plan-WP-06 decision 23), on the starter's shadcn Sidebar
// primitives (widths 240 / 72 / 360 and the `dorodi_sidebar` cookie live in components/ui/sidebar).
// - Expanded: three levels, group > item > sub-item; every node with children folds on its own
//   (a real <button> with aria-expanded, so Tab, Enter and Space work with no extra keys).
// - Rail: level 1 icons only, a tooltip with the name on hover and on keyboard focus; choosing a
//   group expands the bar and opens that group.
// - Drawer (under 768 px): the Radix sheet of the primitive (focus trapped, Escape closes), opened
//   by `SidebarMenuToggle` in the top bar.
// The active item has aria-current="page"; its parents aria-current="true" and the teal text.
import { Link, router, usePage } from '@inertiajs/react';
import {
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Circle,
    LogOut,
    Menu,
    X,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Sidebar, useSidebar } from '@/components/ui/sidebar';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import type { SharedAuth, SidebarState } from '@/types/ui-kit';
import { BrandLogo, PersonInitials } from './brand-logo';
import { later, useLater } from './later';
import { activePath, visibleNodes, waitingIn } from './nav-tree';
import type { NavNode } from './nav-tree';
import { useGroupChoices } from './sidebar-memory';

const SIDEBAR_COOKIE = 'dorodi_sidebar';
const WIDE_QUERY = '(min-width: 1280px)';

/**
 * The first expanded / rail state: the user's cookie (the server reads it into the `sidebar`
 * prop for the first paint); without a choice, 1280 px and up starts expanded, narrower as rail.
 */
export function useInitialSidebarOpen(): boolean {
    const { props } = usePage();
    const server: SidebarState = props.sidebar ?? 'expanded';
    const [open] = useState(() => {
        const chosen = document.cookie
            .split(';')
            .some((part) => part.trim().startsWith(`${SIDEBAR_COOKIE}=`));

        if (chosen || typeof window.matchMedia !== 'function') {
            return server === 'expanded';
        }

        return window.matchMedia(WIDE_QUERY).matches;
    });

    return open;
}

type Ctx = {
    path: string[];
    isOpen: (key: string) => boolean;
    toggle: (key: string, open: boolean) => void;
    label: (node: NavNode) => string;
    count: (node: NavNode, active: boolean) => ReactNode;
    onNavigate: () => void;
};

function Chevron({
    open,
    tone,
}: {
    open: boolean;
    tone: 'default' | 'primary';
}) {
    return (
        <Icon icon={open ? ChevronDown : ChevronRight} size="sm" tone={tone} />
    );
}

/**
 * A name in the menu. The bar of a wide screen has one line for it and cuts the rest; the drawer of a phone shows every word,
 * on as many lines as it needs, for there a finger has no way to ask for the rest.
 */
const nameInMenu =
    'truncate max-md:overflow-visible max-md:text-clip max-md:whitespace-normal max-md:break-words';

/** A folding row (level 1 group or level 2 item with sub-items). */
function FoldButton({
    node,
    level,
    ctx,
    children,
}: {
    node: NavNode;
    level: 1 | 2;
    ctx: Ctx;
    children: ReactNode;
}) {
    const id = useId();
    const open = ctx.isOpen(node.key);
    const inPath = ctx.path.includes(node.key);

    return (
        <li>
            <button
                type="button"
                aria-expanded={open}
                aria-controls={id}
                aria-current={inPath ? 'true' : undefined}
                data-active-parent={inPath || undefined}
                onClick={() => ctx.toggle(node.key, !open)}
                className={cn(
                    'flex w-full items-center gap-3 rounded-sm text-left transition-colors hover:bg-surface-sunken motion-reduce:transition-none max-md:h-auto max-md:min-h-touch max-md:py-2',
                    level === 1
                        ? 'h-10 pr-2 pl-3 text-label'
                        : 'h-9 pr-3 pl-11',
                    level === 2 &&
                        (inPath ? 'text-label' : 'text-caption-regular'),
                    inPath ? 'text-text-link' : 'text-text-primary',
                )}
            >
                {level === 1 ? (
                    <Icon
                        icon={node.icon ?? Circle}
                        tone={inPath ? 'primary' : 'default'}
                        className="size-5"
                    />
                ) : null}
                <span className={cn('min-w-0 flex-1', nameInMenu)}>
                    {ctx.label(node)}
                </span>
                {ctx.count(node, false)}
                <Chevron open={open} tone={inPath ? 'primary' : 'default'} />
            </button>
            <ul id={id} hidden={!open} className="mt-0.5 flex flex-col gap-0.5">
                {children}
            </ul>
        </li>
    );
}

function LeafLink({
    node,
    level,
    ctx,
}: {
    node: NavNode;
    level: 1 | 2 | 3;
    ctx: Ctx;
}) {
    const active = ctx.path[ctx.path.length - 1] === node.key;

    return (
        <li>
            <Link
                href={node.href ?? '#'}
                aria-current={active ? 'page' : undefined}
                onClick={ctx.onNavigate}
                className={cn(
                    'flex w-full items-center rounded-sm transition-colors motion-reduce:transition-none max-md:h-auto max-md:min-h-touch',
                    active
                        ? 'bg-surface-primary-subtle text-label text-text-link'
                        : 'text-caption-regular hover:bg-surface-sunken',
                    level === 1 && 'h-10 gap-3 pr-2 pl-3 max-md:py-2',
                    level === 2 && 'h-9 gap-3 pr-3 pl-11 max-md:py-2',
                    level === 3 && 'h-8 items-stretch pr-3 pl-12.5',
                    !active &&
                        (level === 3
                            ? 'text-text-secondary'
                            : 'text-text-primary'),
                )}
            >
                {level === 1 ? (
                    <Icon
                        icon={node.icon ?? Circle}
                        tone={active ? 'primary' : 'default'}
                        className="size-5"
                    />
                ) : null}
                {level === 3 ? (
                    <span
                        aria-hidden="true"
                        className={cn(
                            'w-0.5 shrink-0',
                            active ? 'bg-surface-primary' : 'bg-border-default',
                        )}
                    />
                ) : null}
                <span
                    className={cn(
                        'min-w-0 flex-1',
                        nameInMenu,
                        level === 3 &&
                            'flex items-center gap-3 pl-3 max-md:py-2',
                    )}
                >
                    <span className={cn('min-w-0 flex-1', nameInMenu)}>
                        {ctx.label(node)}
                    </span>
                    {level === 3 ? ctx.count(node, active) : null}
                </span>
                {level === 3 ? null : ctx.count(node, active)}
            </Link>
        </li>
    );
}

function Tree({
    nodes,
    level,
    ctx,
}: {
    nodes: readonly NavNode[];
    level: 1 | 2 | 3;
    ctx: Ctx;
}) {
    return nodes.map((node) =>
        node.children && level < 3 ? (
            <FoldButton
                key={node.key}
                node={node}
                level={level as 1 | 2}
                ctx={ctx}
            >
                <Tree
                    nodes={node.children}
                    level={(level + 1) as 2 | 3}
                    ctx={ctx}
                />
            </FoldButton>
        ) : (
            <LeafLink key={node.key} node={node} level={level} ctx={ctx} />
        ),
    );
}

const railNames = later(() => import('@/components/ui/tooltip'));

/** The icons of the folded menu. Their names beside them come after the first look (later.ts); until then the browser shows them. */
function Rail({
    nodes,
    ctx,
    onExpand,
}: {
    nodes: readonly NavNode[];
    ctx: Ctx;
    onExpand: (key: string) => void;
}) {
    const [names, box] = useLater(railNames);

    return (
        <div ref={box}>
            <ul className="flex flex-col items-center gap-1">
                {nodes.map((node) => (
                    <RailItem
                        key={node.key}
                        node={node}
                        ctx={ctx}
                        names={names}
                        onExpand={onExpand}
                    />
                ))}
            </ul>
        </div>
    );
}

function RailItem({
    node,
    ctx,
    names,
    onExpand,
}: {
    node: NavNode;
    ctx: Ctx;
    names: typeof import('@/components/ui/tooltip') | null;
    onExpand: (key: string) => void;
}) {
    const label = ctx.label(node);
    const inPath = ctx.path.includes(node.key);
    const classes = cn(
        'flex size-12 items-center justify-center rounded-sm transition-colors hover:bg-surface-sunken motion-reduce:transition-none',
        node.children
            ? inPath && 'border-[1.5px] border-border-focus'
            : inPath && 'bg-surface-primary-subtle',
    );
    const glyph = (
        <Icon
            icon={node.icon ?? Circle}
            tone={inPath ? 'primary' : 'default'}
            className="size-5"
        />
    );

    const title = names ? undefined : label;
    const item = node.children ? (
        <button
            type="button"
            title={title}
            aria-label={label}
            aria-current={inPath ? 'true' : undefined}
            onClick={() => onExpand(node.key)}
            className={classes}
        >
            {glyph}
        </button>
    ) : (
        <Link
            href={node.href ?? '#'}
            title={title}
            aria-label={label}
            aria-current={inPath ? 'page' : undefined}
            className={classes}
        >
            {glyph}
        </Link>
    );

    if (!names) {
        return <li>{item}</li>;
    }

    const { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } = names;

    return (
        <li>
            <TooltipProvider delayDuration={0}>
                <Tooltip>
                    <TooltipTrigger asChild>{item}</TooltipTrigger>
                    <TooltipContent
                        side="right"
                        className="px-3 py-2 text-label text-text-on-inverse [--tooltip-bg:var(--color-surface-inverse-deep)]"
                    >
                        {label}
                    </TooltipContent>
                </Tooltip>
            </TooltipProvider>
        </li>
    );
}

const squareButton =
    'relative inline-flex size-8 shrink-0 items-center justify-center rounded-sm border border-border-default text-icon-default transition-colors after:absolute after:-inset-1.5 hover:bg-surface-sunken motion-reduce:transition-none';

export type NavSidebarProps = {
    nodes: readonly NavNode[];
    /** The surface name over the menu ("ADMIN PANEL"), already translated. */
    areaLabel: string;
    /** Forces the active item (otherwise found from the page URL); `null` marks none. */
    activeKey?: string | null;
    /** The person block at the bottom (`SidebarUser`). */
    footer?: ReactNode;
    /** Inside a gallery box instead of fixed to the window (dev gallery only). */
    embedded?: boolean;
    /** Overrides `auth.permissions` (the gallery's role views); display only, never security. */
    permissions?: readonly string[];
    /**
     * Names the landmarks when a page shows more than one sidebar: the menu (otherwise "Main
     * menu") and the sidebar region (otherwise the area name).
     */
    label?: string;
};

export function NavSidebar({
    nodes,
    areaLabel,
    activeKey,
    footer,
    embedded = false,
    permissions: permissionsOverride,
    label,
}: NavSidebarProps) {
    const { t } = useI18n();
    const format = useFormat();
    const page = usePage();
    const auth = page.props.auth as Partial<SharedAuth> | undefined;
    const permissions = permissionsOverride ?? auth?.permissions;
    const shown = useMemo(
        () => visibleNodes(nodes, permissions ?? []),
        [nodes, permissions],
    );
    const path = useMemo(
        () => activePath(shown, page.url, activeKey),
        [shown, page.url, activeKey],
    );
    const [choices, choose] = useGroupChoices(auth?.user?.id);
    const { state, isMobile, setOpen, setOpenMobile } = useSidebar();
    const rail = !isMobile && state === 'collapsed';

    const ctx: Ctx = {
        path,
        isOpen: (key) => choices[key] ?? path.includes(key),
        toggle: choose,
        label: (node) => t(node.labelKey),
        count: (node, active) => {
            const waiting = waitingIn(node, page.props.menuCounts ?? {});

            // An open group shows its items, and each of them its own number.
            if (waiting === 0 || (node.children && ctx.isOpen(node.key))) {
                return null;
            }

            return (
                <span
                    className={cn(
                        'shrink-0 rounded-full px-2 py-0.5 text-small',
                        active
                            ? 'bg-surface-primary text-text-on-primary'
                            : 'bg-surface-sunken text-text-secondary',
                    )}
                >
                    <span aria-hidden="true">{format.number(waiting)}</span>
                    <span className="sr-only">
                        {t('nav.sidebar.count', { count: waiting })}
                    </span>
                </span>
            );
        },
        onNavigate: () => {
            if (isMobile) {
                setOpenMobile(false);
            }
        },
    };

    return (
        <Sidebar
            collapsible="icon"
            className={embedded ? 'absolute h-full' : undefined}
            mobileTitle={t('nav.sidebar.label')}
            mobileDescription={t('nav.sidebar.drawer_description')}
        >
            {/* One named region: brand, menu and person block all sit in a landmark. */}
            <section
                aria-label={label ?? areaLabel}
                className={cn(
                    'flex h-full flex-col gap-1 bg-surface-card px-3 py-4',
                    rail && 'items-center',
                )}
            >
                {rail ? (
                    <div className="flex flex-col items-center gap-3 pb-3">
                        <BrandLogo markOnly size="md" />
                        <button
                            type="button"
                            aria-label={t('nav.sidebar.unfold')}
                            aria-expanded={false}
                            onClick={() => setOpen(true)}
                            className={squareButton}
                        >
                            <Icon icon={ChevronRight} size="sm" />
                        </button>
                    </div>
                ) : (
                    <div className="flex h-10 items-center justify-between pb-2 pl-2">
                        <BrandLogo />
                        {isMobile ? (
                            <button
                                type="button"
                                aria-label={t('nav.menu.close')}
                                onClick={() => setOpenMobile(false)}
                                className={squareButton}
                            >
                                <Icon icon={X} size="sm" />
                            </button>
                        ) : (
                            <button
                                type="button"
                                aria-label={t('nav.sidebar.fold')}
                                aria-expanded={true}
                                onClick={() => setOpen(false)}
                                className={squareButton}
                            >
                                <Icon icon={ChevronLeft} size="sm" />
                            </button>
                        )}
                    </div>
                )}
                <nav
                    aria-label={label ?? t('nav.sidebar.label')}
                    className="flex min-h-0 flex-1 flex-col overflow-y-auto"
                >
                    {rail ? (
                        <Rail
                            nodes={shown}
                            ctx={ctx}
                            onExpand={(key) => {
                                choose(key, true);
                                setOpen(true);
                            }}
                        />
                    ) : (
                        <>
                            <p className="px-3 pt-3 pb-1.5 text-overline text-text-muted">
                                {areaLabel}
                            </p>
                            <ul className="flex flex-col gap-0.5">
                                <Tree nodes={shown} level={1} ctx={ctx} />
                            </ul>
                        </>
                    )}
                </nav>
                {footer ? (
                    <div className="w-full border-t border-border-default pt-3">
                        {footer}
                    </div>
                ) : null}
            </section>
        </Sidebar>
    );
}

/**
 * The person at the bottom of the sidebar: initials, name, role and the sign-out icon button
 * (Figma Sidebar 163:3225). The rail shows only the initials. Sign out posts to the logout route
 * (`/sign-out`, plan-WP-07) unless the page passes `onSignOut` (the gallery passes one that does
 * nothing).
 */
export function SidebarUser({
    name,
    roleName,
    initials,
    signOutHref = '/sign-out',
    onSignOut,
}: {
    name: string;
    roleName: string;
    initials?: string;
    /** POST target of sign out; default `/sign-out`. */
    signOutHref?: string;
    /** Replaces the POST (gallery demos). */
    onSignOut?: () => void;
}) {
    const { t } = useI18n();
    const { state, isMobile } = useSidebar();

    if (!isMobile && state === 'collapsed') {
        return (
            <div className="flex justify-center">
                <PersonInitials name={name} initials={initials} />
                <span className="sr-only">{name}</span>
            </div>
        );
    }

    return (
        <div className="flex items-center gap-3 pl-1">
            <PersonInitials name={name} initials={initials} />
            <div className="flex min-w-0 flex-1 flex-col">
                <span
                    className={cn('text-label text-text-primary', nameInMenu)}
                >
                    {name}
                </span>
                <span className={cn('text-small text-text-muted', nameInMenu)}>
                    {roleName}
                </span>
            </div>
            <button
                type="button"
                aria-label={t('nav.sign_out')}
                onClick={() =>
                    onSignOut ? onSignOut() : router.post(signOutHref)
                }
                className="inline-flex size-touch shrink-0 items-center justify-center rounded-full text-icon-default hover:bg-surface-sunken"
            >
                <Icon icon={LogOut} className="size-5" />
            </button>
        </div>
    );
}

/** The menu button of a top bar under 768 px; opens the sidebar drawer. */
export function SidebarMenuToggle({
    icon = Menu,
    className,
}: {
    icon?: LucideIcon;
    className?: string;
}) {
    const { t } = useI18n();
    const { isMobile, openMobile, setOpenMobile } = useSidebar();
    const button = useRef<HTMLButtonElement>(null);
    const wasOpen = useRef(openMobile);

    // The drawer is not opened by a Radix trigger, so Radix cannot hand focus back: do it here.
    useEffect(() => {
        if (wasOpen.current && !openMobile) {
            button.current?.focus();
        }

        wasOpen.current = openMobile;
    }, [openMobile]);

    if (!isMobile) {
        return null;
    }

    return (
        <button
            ref={button}
            type="button"
            aria-label={t('nav.menu.open')}
            aria-expanded={openMobile}
            onClick={() => setOpenMobile(!openMobile)}
            className={cn(
                'inline-flex size-touch shrink-0 items-center justify-center rounded-sm bg-surface-primary-subtle text-text-link',
                className,
            )}
        >
            <Icon icon={icon} />
        </button>
    );
}
