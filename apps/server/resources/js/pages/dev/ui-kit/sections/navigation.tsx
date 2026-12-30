// Gallery section of group NAVIGATION (plan-WP-06 "Parallel groups"): the CR-15 sidebar expanded,
// as rail and with the role filter; the top bars; the person picker and user menu; language and
// low data; the acting-for bars and the sample ribbon; the website footer. The five layouts have
// their own pages (/dev/ui-kit/layouts/*), where the drawer shows under 768 px.
import { useState } from 'react';
import type { ReactNode } from 'react';
import { SidebarProvider } from '@/components/ui/sidebar';
import { useI18n } from '@/kit/i18n/i18n';
import { AccountSwitcher, UserMenu } from '@/kit/navigation/account';
import { ActingForBar } from '@/kit/navigation/acting-for-bar';
import { SampleDataRibbon } from '@/kit/navigation/bars';
import {
    LanguageToggle,
    LargeTextToggle,
    LowDataToggle,
} from '@/kit/navigation/preferences';
import type { NavNode } from '@/kit/navigation/nav-tree';
import { NavSidebar, SidebarUser } from '@/kit/navigation/sidebar';
import {
    NotificationsButton,
    StatusChip,
    TopBarSearch,
    WebsiteTopBar,
    WorkTopBar,
} from '@/kit/navigation/top-bars';
import { WebsiteFooter } from '@/kit/navigation/website-footer';
import {
    websiteFooterColumns,
    websiteLinks,
} from '@/kit/navigation/website-links';
import { adminMenu, adminPermissions, financePermissions } from '../demo-menus';

const languageHrefs = {
    bn: '/dev/ui-kit?lang=bn',
    en: '/dev/ui-kit?lang=en',
};

function Row({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-3 border-b border-border-default py-5">
            <h3 className="text-overline text-text-secondary">{title}</h3>
            <div className="flex flex-wrap items-start gap-4">{children}</div>
        </div>
    );
}

function SidebarBox({
    caption,
    startOpen,
    permissions,
    nodes = adminMenu,
    activeKey = 'applications',
    roleName,
}: {
    caption: string;
    startOpen: boolean;
    permissions: readonly string[];
    nodes?: readonly NavNode[];
    activeKey?: string;
    roleName: string;
}) {
    const { t } = useI18n();
    const [open, setOpen] = useState(startOpen);

    return (
        <figure className="flex flex-col gap-2">
            <figcaption className="text-caption text-text-secondary">
                {caption}
            </figcaption>
            <div className="relative h-[56rem] overflow-hidden rounded-md border border-border-default bg-surface-page">
                <SidebarProvider
                    open={open}
                    onOpenChange={setOpen}
                    className="h-full min-h-0"
                >
                    <NavSidebar
                        embedded
                        nodes={nodes}
                        label={caption}
                        activeKey={activeKey}
                        permissions={permissions}
                        areaLabel={t('nav.area.admin')}
                        footer={
                            <SidebarUser
                                name={t('nav.demo.admin')}
                                roleName={roleName}
                                onSignOut={() => undefined}
                            />
                        }
                    />
                </SidebarProvider>
            </div>
        </figure>
    );
}

export default function NavigationSection() {
    const { t, locale } = useI18n();
    const [person, setPerson] = useState('me');
    const people = [
        {
            id: 'me',
            name: t('nav.demo.person.self'),
            detail: t('nav.demo.detail.self'),
            initials: 'RK',
            self: true,
        },
        {
            id: 'father',
            name: t('nav.demo.person.father'),
            detail: t('nav.demo.detail.father'),
            initials: 'FA',
        },
        {
            id: 'daughter',
            name: t('nav.demo.person.daughter'),
            detail: t('nav.demo.detail.daughter'),
            initials: 'AY',
        },
    ];

    return (
        <div className="flex flex-col">
            <Row title={t('nav.demo.section.sidebar')}>
                <SidebarBox
                    caption={t('nav.demo.expanded')}
                    startOpen
                    permissions={adminPermissions}
                    roleName={t('nav.demo.role.admin')}
                />
                <SidebarBox
                    caption={t('nav.demo.rail')}
                    startOpen={false}
                    permissions={adminPermissions}
                    roleName={t('nav.demo.role.admin')}
                />
                <SidebarBox
                    caption={t('nav.demo.finance')}
                    startOpen
                    permissions={financePermissions}
                    activeKey="payouts"
                    roleName={t('nav.demo.role.finance')}
                />
                <p className="max-w-xs text-body text-text-secondary">
                    {t('nav.demo.drawer_hint')}
                </p>
            </Row>
            <Row title={t('nav.demo.section.top_bars')}>
                <div className="flex w-full flex-col gap-4">
                    <WorkTopBar
                        withMenuButton={false}
                        titleTag="p"
                        title={t('nav.console.queue')}
                        search={
                            <TopBarSearch
                                name="q-console"
                                placeholder={t('nav.search.console')}
                            />
                        }
                        status={
                            <StatusChip tone="success">
                                {t('nav.status.online')}
                            </StatusChip>
                        }
                        actions={
                            <>
                                <NotificationsButton
                                    href="/dev/ui-kit"
                                    count={3}
                                />
                                <UserMenu
                                    name={t('nav.demo.doctor')}
                                    roleName={t('nav.demo.role.doctor')}
                                    initials="SI"
                                />
                            </>
                        }
                    />
                    <WorkTopBar
                        withMenuButton={false}
                        titleTag="p"
                        title={t('admin_nav.applications')}
                        search={
                            <TopBarSearch
                                name="q-admin"
                                placeholder={t('nav.search.admin')}
                            />
                        }
                        status={
                            <StatusChip tone="warning">
                                {t('nav.status.sandbox')}
                            </StatusChip>
                        }
                        actions={
                            <>
                                <NotificationsButton href="/dev/ui-kit" />
                                <UserMenu
                                    name={t('nav.demo.admin')}
                                    roleName={t('nav.demo.role.admin')}
                                    initials="AD"
                                />
                            </>
                        }
                    />
                    <WebsiteTopBar
                        links={websiteLinks(locale)}
                        signInHref="/login"
                        bookHref={`/${locale}/doctors`}
                    />
                </div>
            </Row>
            <Row title={t('nav.demo.section.account')}>
                <AccountSwitcher
                    people={people}
                    currentId={person}
                    onSelect={setPerson}
                    onAdd={() => undefined}
                />
                <UserMenu
                    name={t('nav.demo.admin')}
                    roleName={t('nav.demo.role.admin')}
                    signOutHref="/logout"
                />
            </Row>
            <Row title={t('nav.demo.section.language')}>
                <LanguageToggle />
                <LanguageToggle variant="link" />
                <LanguageToggle variant="inline" />
                <LanguageToggle variant="link" hrefs={languageHrefs} />
                <LanguageToggle variant="inline" hrefs={languageHrefs} />
                <LowDataToggle />
                <LargeTextToggle />
            </Row>
            <Row title={t('nav.demo.section.acting_for')}>
                <div className="flex w-full flex-col gap-2">
                    <ActingForBar
                        kind="caregiver"
                        name={t('nav.demo.person.father')}
                        onEnd={() => undefined}
                    />
                    <ActingForBar
                        kind="guardian"
                        name={t('nav.demo.person.daughter')}
                        onEnd={() => undefined}
                    />
                    <ActingForBar
                        kind="health_worker"
                        name={t('nav.demo.person.self')}
                        onEnd={() => undefined}
                    />
                    <SampleDataRibbon show />
                </div>
            </Row>
            <Row title={t('nav.demo.section.footer')}>
                <div className="w-full overflow-hidden rounded-md">
                    <WebsiteFooter columns={websiteFooterColumns(locale)} />
                </div>
            </Row>
        </div>
    );
}
