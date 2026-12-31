// AD-03 admin home with the active role picker (plan-WP-07 decision 34): a staff member holding
// several roles picks the one to work as. It sets the menu focus and the role written in the audit
// trail; the permissions stay the sum of every role held (spec/03 principle 3).
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ChevronRight, UserRoundCog } from 'lucide-react';
import { useId, useState } from 'react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Icon } from '@/kit/icons/icon';
import { useI18n } from '@/kit/i18n/i18n';
import { adminNav } from '@/kit/navigation/admin-nav';
import { visibleNodes } from '@/kit/navigation/nav-tree';
import type { NavNode } from '@/kit/navigation/nav-tree';
import type { AdminHomePageProps } from '@/types/auth-pages';
import { HomeWork } from './home-work';

export default function AdminHome({
    roles,
    activeRole,
    actions,
    lateEmergencies,
    work,
}: AdminHomePageProps) {
    const { t } = useI18n();
    const [role, setRole] = useState<string | undefined>(
        activeRole ?? undefined,
    );
    const [busy, setBusy] = useState(false);
    const active = roles.find((item) => item.code === activeRole);

    return (
        <AuthWorkArea
            surface="admin"
            title={t('auth.home.title')}
            activeKey="home"
        >
            <Head title={t('auth.home.title')} />
            <div className="mx-auto flex w-full max-w-5xl flex-col gap-6">
                <RoleWelcome roleName={(active ?? roles[0])?.name ?? null} />
                {lateEmergencies === null ? null : (
                    <Alert
                        tone="danger"
                        title={t('recording_office.emergency.home', {
                            count: lateEmergencies.count,
                        })}
                    >
                        <Link
                            href={lateEmergencies.url}
                            className="text-text-link underline"
                        >
                            {t('recording_office.emergency.review')}
                        </Link>
                    </Alert>
                )}
                {work ? <HomeWork work={work} /> : null}
                {roles.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={UserRoundCog}
                        title={t('auth.roles.none_title')}
                        message={t('auth.roles.none_body')}
                    />
                ) : (
                    <section className="flex flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
                        <h2 className="text-h2 text-text-primary">
                            {t('auth.roles.title')}
                        </h2>
                        <p
                            role="status"
                            className="text-body text-text-primary"
                        >
                            {active
                                ? t('auth.roles.working_as', {
                                      role: active.name,
                                  })
                                : t('auth.roles.pick_one')}
                        </p>
                        <p className="text-body text-text-secondary">
                            {t('auth.roles.explain')}
                        </p>
                        {roles.length > 1 ? (
                            <form
                                noValidate
                                className="flex flex-col gap-4"
                                onSubmit={(event) => {
                                    event.preventDefault();

                                    if (!role || role === activeRole) {
                                        return;
                                    }

                                    router.post(
                                        actions.setActiveRole,
                                        { role },
                                        {
                                            preserveScroll: true,
                                            onStart: () => setBusy(true),
                                            onFinish: () => setBusy(false),
                                        },
                                    );
                                }}
                            >
                                <RadioGroup
                                    label={t('auth.roles.label')}
                                    value={role}
                                    onChange={setRole}
                                    options={roles.map((item) => ({
                                        value: item.code,
                                        label: item.name,
                                    }))}
                                />
                                <Button
                                    type="submit"
                                    className="self-start"
                                    loading={busy}
                                    disabled={!role || role === activeRole}
                                >
                                    {t('auth.roles.switch')}
                                </Button>
                            </form>
                        ) : null}
                    </section>
                )}
                <YourMenu />
            </div>
        </AuthWorkArea>
    );
}

type SharedHome = {
    auth?: {
        user?: { name?: string | null } | null;
        permissions?: string[];
    } | null;
};

/** The pages of the admin menu this person may open, flattened, Home itself left out. */
function menuPages(permissions: readonly string[]): NavNode[] {
    const leaves = (nodes: readonly NavNode[]): NavNode[] =>
        nodes.flatMap((node) =>
            node.children ? leaves(node.children) : node.href ? [node] : [],
        );

    return leaves(visibleNodes(adminNav, permissions)).filter(
        (node) => node.key !== 'home',
    );
}

/** AD-03 (plan-WP-09 decision 46): the welcome with the person's name and the role worked as. */
function RoleWelcome({ roleName }: { roleName: string | null }) {
    const { t } = useI18n();
    const { props } = usePage();
    const name = (props as unknown as SharedHome).auth?.user?.name ?? null;

    if (!name || !/\p{L}/u.test(name)) {
        return null;
    }

    return (
        <section className="flex flex-col gap-1">
            <h2 className="text-h2 text-text-primary">
                {t('admin_common.home.welcome', { name })}
            </h2>
            {roleName ? (
                <p className="text-body text-text-secondary">
                    {t('admin_common.home.signed_in_as', { role: roleName })}
                </p>
            ) : null}
        </section>
    );
}

/** AD-03 "Your menu" card: the same filter as the sidebar (any one key of an item is enough). */
function YourMenu() {
    const { t } = useI18n();
    const { props } = usePage();
    const permissions =
        (props as unknown as SharedHome).auth?.permissions ?? [];
    const pages = menuPages(permissions);
    const headingId = useId();

    return (
        <section
            aria-labelledby={headingId}
            className="flex flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4"
        >
            <h2 id={headingId} className="text-h2 text-text-primary">
                {t('admin_common.home.your_menu')}
            </h2>
            {pages.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('admin_common.home.menu_empty')}
                </p>
            ) : (
                <>
                    <p className="text-small text-text-secondary">
                        {t('admin_common.home.menu_count', {
                            count: pages.length,
                        })}
                    </p>
                    <ul className="flex flex-col divide-y divide-border-default">
                        {pages.map((page) => (
                            <li key={page.key}>
                                <Link
                                    href={page.href ?? '#'}
                                    className="flex min-h-touch items-center justify-between gap-3 py-2 text-body text-text-primary hover:text-text-link"
                                >
                                    {t(page.labelKey)}
                                    <Icon icon={ChevronRight} size="sm" />
                                </Link>
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </section>
    );
}
