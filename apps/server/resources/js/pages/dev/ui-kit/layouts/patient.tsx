// Layout demo: PatientWebLayout (WB-17, CR-15 sidebar) in the chosen state (plan-WP-06 decision 29).
// Picking a family member in the person picker shows the acting-for bar.
import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { PageStateBlock } from '@/kit/layouts/page-state';
import { PatientWebLayout } from '@/kit/layouts/work-area-layouts';
import { AccountSwitcher } from '@/kit/navigation/account';
import { ActingForBar } from '@/kit/navigation/acting-for-bar';
import { DemoCards, DemoStateLinks, demoState } from '../demo-content';
import type { DemoProps } from '../demo-content';
import { patientMenu } from '../demo-menus';

export default function PatientLayoutDemo({ state, switches }: DemoProps) {
    const { t } = useI18n();
    const current = demoState(state);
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
    const chosen = people.find((item) => item.id === person);

    return (
        <>
            <Head title={t('nav.patient.home')} />
            <PatientWebLayout
                // The gallery never signs anyone out.
                onSignOut={() => undefined}
                title={t('nav.patient.home')}
                nav={patientMenu}
                activeKey="home"
                user={{
                    name: t('nav.demo.person.self'),
                    role: t('nav.demo.role.patient'),
                    initials: 'RK',
                }}
                notifications={{
                    href: '/dev/ui-kit/layouts/patient',
                    count: 1,
                }}
                accountSwitcher={
                    <AccountSwitcher
                        people={people}
                        currentId={person}
                        onSelect={setPerson}
                        onAdd={() => undefined}
                    />
                }
                actingFor={
                    chosen && person !== 'me' ? (
                        <ActingForBar
                            kind="guardian"
                            name={chosen.name}
                            onEnd={() => setPerson('me')}
                        />
                    ) : null
                }
            >
                <DemoStateLinks
                    layout="patient"
                    state={current}
                    switches={switches}
                />
                <PageStateBlock
                    state={current}
                    partialReason="offline_cached"
                    onRetry={() => router.reload()}
                >
                    <DemoCards />
                </PageStateBlock>
            </PatientWebLayout>
        </>
    );
}
