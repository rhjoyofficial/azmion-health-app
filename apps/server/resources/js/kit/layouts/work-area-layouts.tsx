// The three web work areas with the CR-15 sidebar (plan-WP-06 decision 22, spec/01 section 3):
// PatientWebLayout (WB-17, Bangla first, person picker, acting-for bar), ConsoleLayout (DC-04,
// duty status, 1440 and 360 wide) and AdminLayout (AD-04, role-filtered menu, SAMPLE DATA ribbon).
// Each has the skip link, a <header>, the labelled sidebar <nav>, the banner and toast slots and
// <main id="main">. The page renders its own <Head title> (Inertia's Head belongs to the page).
import type { ReactNode } from 'react';
import { SidebarProvider } from '@/components/ui/sidebar';
import { PickedPersonBar } from '@/kit/accounts/acting-for-bar';
import { FailedNote } from '@/kit/feedback/failed';
import { useFailedWrites } from '@/kit/feedback/failed-writes';
import { useI18n } from '@/kit/i18n/i18n';
import { UserMenu } from '@/kit/navigation/account';
import { SampleDataRibbon, SkipLink } from '@/kit/navigation/bars';
import type { NavNode } from '@/kit/navigation/nav-tree';
import {
    NavSidebar,
    SidebarUser,
    useInitialSidebarOpen,
} from '@/kit/navigation/sidebar';
import {
    NotificationsButton,
    TopBarSearch,
    WorkTopBar,
} from '@/kit/navigation/top-bars';
import { NoticesBell } from '@/kit/notices/bell';
import type { NoticesHref } from '@/kit/notices/bell';
import { LayoutBanners } from './slots';

export type LayoutUser = { name: string; role: string; initials?: string };

type Common = {
    /** The page title shown in the top bar (the page's h1). */
    title: string;
    /** The menu tree; nodes the user may not open are hidden by `auth.permissions`. */
    nav: readonly NavNode[];
    /** Forces the active menu item (otherwise found from the URL); `null` marks none. */
    activeKey?: string | null;
    /** Overrides `auth.permissions` for the menu filter (gallery role views only). */
    permissions?: readonly string[];
    user: LayoutUser;
    /** POST target of sign out; default the logout route (Wayfinder `logout()`). */
    signOutHref?: string;
    /** Replaces the sign-out POST in the sidebar footer (gallery demos only). */
    onSignOut?: () => void;
    notifications?: { href: string; count?: number };
    /** Page banners under the top bar, after the offline banner. */
    banner?: ReactNode;
    children: ReactNode;
};

function WorkArea({
    areaLabel,
    nav,
    activeKey,
    permissions,
    user,
    signOutHref,
    onSignOut,
    ribbon,
    topBar,
    banner,
    children,
}: Pick<
    Common,
    | 'nav'
    | 'activeKey'
    | 'permissions'
    | 'user'
    | 'signOutHref'
    | 'onSignOut'
    | 'banner'
    | 'children'
> & {
    areaLabel: string;
    ribbon?: ReactNode;
    topBar: ReactNode;
}) {
    const initialOpen = useInitialSidebarOpen();

    // A write without an answer is told on every signed-in page, whoever sent it.
    useFailedWrites();

    return (
        <SidebarProvider defaultOpen={initialOpen} className="bg-surface-page">
            <SkipLink />
            <NavSidebar
                nodes={nav}
                areaLabel={areaLabel}
                activeKey={activeKey}
                permissions={permissions}
                footer={
                    <SidebarUser
                        name={user.name}
                        roleName={user.role}
                        initials={user.initials}
                        signOutHref={signOutHref}
                        onSignOut={onSignOut}
                    />
                }
            />
            <div className="flex min-w-0 flex-1 flex-col">
                {ribbon}
                {topBar}
                <LayoutBanners>{banner}</LayoutBanners>
                <main
                    id="main"
                    tabIndex={-1}
                    className="flex-1 p-6 outline-none max-md:p-4"
                >
                    <FailedNote place="frame" className="mb-6" />
                    {children}
                </main>
            </div>
        </SidebarProvider>
    );
}

/** A page of the gallery brings its own numbers; every real page has the bell of the shared props. */
function notificationsOf(
    notifications: Common['notifications'],
    href: NoticesHref,
) {
    return notifications ? (
        <NotificationsButton
            href={notifications.href}
            count={notifications.count}
        />
    ) : (
        <NoticesBell href={href} />
    );
}

export function PatientWebLayout({
    title,
    accountSwitcher,
    actingFor,
    notifications,
    banner,
    ...rest
}: Common & {
    /** AccountSwitcher: whose records the page shows. */
    accountSwitcher?: ReactNode;
    /**
     * The acting-for bar. Left out, the layout shows the bar of the picked person of the shared
     * props by itself (WP-08: kit/accounts PickedPersonBar, nothing while nobody is picked);
     * `null` shows no bar at all.
     */
    actingFor?: ReactNode;
}) {
    const { t } = useI18n();
    const bar = actingFor === undefined ? <PickedPersonBar /> : actingFor;

    return (
        <WorkArea
            {...rest}
            areaLabel={t('nav.area.patient')}
            banner={
                <>
                    {bar}
                    {banner}
                </>
            }
            topBar={
                <WorkTopBar
                    title={title}
                    actions={
                        <>
                            {notificationsOf(notifications, '/app/notices')}
                            {accountSwitcher}
                        </>
                    }
                />
            }
        />
    );
}

export function ConsoleLayout({
    title,
    status,
    search,
    notifications,
    ...rest
}: Common & {
    /** The duty status chip or switch ("Online for calls"). */
    status?: ReactNode;
    /** Replaces the default search box; `false` hides it. */
    search?: ReactNode | false;
}) {
    const { t } = useI18n();

    return (
        <WorkArea
            {...rest}
            areaLabel={t('nav.area.console')}
            topBar={
                <WorkTopBar
                    title={title}
                    search={
                        search === false
                            ? null
                            : (search ?? (
                                  <TopBarSearch
                                      placeholder={t('nav.search.console')}
                                  />
                              ))
                    }
                    status={status}
                    actions={
                        <>
                            {notificationsOf(notifications, '/console/notices')}
                            <UserMenu
                                name={rest.user.name}
                                roleName={rest.user.role}
                                initials={rest.user.initials}
                                signOutHref={rest.signOutHref}
                            />
                        </>
                    }
                />
            }
        />
    );
}

export function AdminLayout({
    title,
    status,
    search,
    notifications,
    sampleMode,
    ...rest
}: Common & {
    /** The Sandbox chip and other panel-wide states. */
    status?: ReactNode;
    search?: ReactNode | false;
    /** Overrides the `sampleMode` shared prop (gallery only). */
    sampleMode?: boolean;
}) {
    const { t } = useI18n();

    return (
        <WorkArea
            {...rest}
            areaLabel={t('nav.area.admin')}
            ribbon={<SampleDataRibbon show={sampleMode} />}
            topBar={
                <WorkTopBar
                    title={title}
                    search={
                        search === false
                            ? null
                            : (search ?? (
                                  <TopBarSearch
                                      placeholder={t('nav.search.admin')}
                                  />
                              ))
                    }
                    status={status}
                    actions={
                        <>
                            {notificationsOf(notifications, '/admin/notices')}
                            <UserMenu
                                name={rest.user.name}
                                roleName={rest.user.role}
                                initials={rest.user.initials}
                                signOutHref={rest.signOutHref}
                            />
                        </>
                    }
                />
            }
        />
    );
}
