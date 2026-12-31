// AD-12 one doctor (plan-WP-11 routes and round table, 1K-b; the lead's file): the shell. The
// facts every reader may see, the two cards that need their own key, and the tabs. The server
// names only the tabs the reader may open and sends the content of the open one; a tab is an
// address of its own. What a tab shows is in ./tabs (one file for each tab, one owner for each),
// found through the registry: a group never edits this file.
import { Link, router } from '@inertiajs/react';
import { useRef } from 'react';
import type { ReactNode } from 'react';
import { Badge } from '@/kit/display/badge';
import { Tabs } from '@/kit/forms/tabs';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import type { DoctorShowPageProps, DoctorTabKey } from '@/types/doctors-pages';
import AccountCard from './cards/account-card';
import StatusCard from './cards/status-card';
import { DoctorMarks, STATUS_TONE, wasApproved } from './marks';
import { doctorTab } from './tabs/registry';

export default function DoctorShow(props: DoctorShowPageProps) {
    const { doctor, tabs, tab, status, account, actions } = props;
    const { t } = useI18n();
    const format = useFormat();
    // The tab list reports one click twice (press, then focus) until the new page is there: one visit only.
    const opening = useRef<DoctorTabKey | null>(null);

    return (
        <AdminPage
            title={[doctor.title, doctor.name].filter(Boolean).join(' ')}
            back={{
                href: actions.back,
                label: t('doctors_common.show.back'),
            }}
        >
            <AdminCard title={t('doctors_common.show.facts')}>
                <span className="flex flex-wrap items-center gap-2">
                    <Badge tone={STATUS_TONE[doctor.status]}>
                        {t(`doctors_common.status.${doctor.status}`)}
                    </Badge>
                    {wasApproved(doctor.status) ? (
                        <DoctorMarks doctor={doctor} />
                    ) : null}
                    {doctor.isSample ? (
                        <Badge tone="sample">{t('common.badge.sample')}</Badge>
                    ) : null}
                </span>
                <dl className="grid gap-4 sm:grid-cols-3">
                    <Fact label={t('doctors_common.column.bmdc')}>
                        <span className="text-mono">{doctor.bmdcNumber}</span>
                    </Fact>
                    <Fact label={t('doctors_common.column.valid_until')}>
                        {doctor.credentialsValidUntil === null
                            ? t('doctors_common.valid_until.none')
                            : format.date(doctor.credentialsValidUntil)}
                    </Fact>
                    {doctor.approvedAt === null ? null : (
                        <Fact label={t('doctors_common.show.approved')}>
                            {doctor.approvedBy === null
                                ? format.date(doctor.approvedAt)
                                : t('doctors_common.show.approved.by', {
                                      date: format.date(doctor.approvedAt),
                                      name: doctor.approvedBy,
                                  })}
                        </Fact>
                    )}
                </dl>
                {actions.performance ? (
                    <Link
                        href={actions.performance}
                        className="inline-flex min-h-touch items-center self-start text-label text-text-link underline-offset-4 hover:underline"
                    >
                        {t('work_numbers.title_office')}
                    </Link>
                ) : null}
            </AdminCard>
            {status ? <StatusCard data={status} page={props} /> : null}
            {account ? <AccountCard data={account} page={props} /> : null}
            {tabs.length === 0 || tab === null ? (
                <p className="text-body text-text-secondary">
                    {t('doctors_common.show.tabs.none')}
                </p>
            ) : (
                <Tabs<DoctorTabKey>
                    label={t('doctors_common.show.tabs')}
                    value={tab}
                    onChange={(key) => {
                        const next = tabs.find((item) => item.key === key);

                        if (!next || key === tab || opening.current === key) {
                            return;
                        }

                        opening.current = key;
                        router.visit(next.url, {
                            preserveScroll: true,
                            onFinish: () => {
                                opening.current = null;
                            },
                        });
                    }}
                    tabs={tabs.map((item) => ({
                        value: item.key,
                        label: t(`doctors_common.tab.${item.key}`),
                        content:
                            item.key === tab
                                ? doctorTab(item.key, props)
                                : null,
                    }))}
                />
            )}
        </AdminPage>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-1">
            <dt className="text-small text-text-secondary">{label}</dt>
            <dd className="text-body text-text-primary">{children}</dd>
        </div>
    );
}
