// AD-03 admin home with the active role picker (plan-WP-07 decision 34): a staff member holding
// several roles picks the one to work as. It sets the menu focus and the role written in the audit
// trail; the permissions stay the sum of every role held (spec/03 principle 3).
import { Head, router } from '@inertiajs/react';
import { UserRoundCog } from 'lucide-react';
import { useState } from 'react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Button } from '@/kit/actions/button';
import { StateBlock } from '@/kit/feedback/state-block';
import { RadioGroup } from '@/kit/forms/radio-group';
import { useI18n } from '@/kit/i18n/i18n';
import type { AdminHomePageProps } from '@/types/auth-pages';

export default function AdminHome({
    roles,
    activeRole,
    actions,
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
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-6">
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
            </div>
        </AuthWorkArea>
    );
}
