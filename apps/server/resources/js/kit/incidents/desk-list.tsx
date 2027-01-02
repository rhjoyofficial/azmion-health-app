// AD-29, the incidents (plan-WP-24 decision 16), the newest first. No patient and no word of what happened stands on this page.
import { Link } from '@inertiajs/react';
import { Button } from '@/kit/actions/button';
import type { DeskFrame } from '@/kit/complaints/parts';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import type { BadgeTone } from '@/kit/display/badge';
import { Badge } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type {
    IncidentRow,
    IncidentsPage,
    IncidentState,
} from '@/types/recording-pages';

const TONES: Record<IncidentState, BadgeTone> = {
    reported: 'warning',
    investigating: 'info',
    action_taken: 'info',
    closed: 'neutral',
};
const SEVERE = ['severe', 'death'];

export function StateOfIncident({ state }: { state: IncidentState }) {
    const { t } = useI18n();

    return (
        <Badge tone={TONES[state]}>{t(`incident_desk.state.${state}`)}</Badge>
    );
}

export function HowBad({ severity }: { severity: string }) {
    const { t } = useI18n();

    return (
        <Badge tone={SEVERE.includes(severity) ? 'danger' : 'neutral'}>
            {t(`incident.severity.${severity}`)}
        </Badge>
    );
}

export function DeskIncidents({
    Frame,
    page: { incidents, severities, newUrl },
}: {
    Frame: DeskFrame;
    page: IncidentsPage;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const columns: Column<IncidentRow>[] = [
        {
            key: 'number',
            header: t('incident_desk.column.number'),
            priority: 1,
            cell: (row) => (
                <Link
                    href={row.url}
                    className="inline-flex min-h-touch items-center text-body-strong whitespace-nowrap text-text-link underline-offset-4 hover:underline"
                >
                    {row.number}
                </Link>
            ),
        },
        {
            key: 'severity',
            header: t('incident_desk.column.severity'),
            priority: 1,
            cell: (row) => <HowBad severity={row.severity} />,
        },
        {
            key: 'kind',
            header: t('incident_desk.column.kind'),
            priority: 3,
            cell: (row) => t(`incident.kind.${row.kind}`),
        },
        {
            key: 'state',
            header: t('incident_desk.column.state'),
            priority: 2,
            cell: (row) => (
                <span className="flex flex-col items-start gap-1">
                    <StateOfIncident state={row.state} />
                    {row.isSelfClosed ? (
                        <span className="text-small text-text-secondary">
                            {t('incident_desk.self_closed')}
                        </span>
                    ) : null}
                </span>
            ),
        },
        {
            key: 'investigator',
            header: t('incident_desk.column.investigator'),
            priority: 3,
            cell: (row) => row.investigator ?? t('incident_desk.nobody'),
        },
        {
            key: 'created',
            header: t('incident_desk.column.created'),
            priority: 4,
            cell: (row) => format.dateTime(row.createdAt),
        },
    ];
    const filters: FilterDef[] = [
        {
            kind: 'select',
            name: 'state',
            label: t('incident_desk.filter.state'),
            options: Object.keys(TONES).map((value) => ({
                value,
                label: t(`incident_desk.state.${value}`),
            })),
        },
        {
            kind: 'select',
            name: 'severity',
            label: t('incident_desk.filter.severity'),
            options: severities.map((value) => ({
                value,
                label: t(`incident.severity.${value}`),
            })),
        },
        {
            kind: 'select',
            name: 'mine',
            label: t('incident_desk.filter.mine'),
            options: [
                { value: '1', label: t('incident_desk.filter.mine_yes') },
            ],
        },
        {
            kind: 'select',
            name: 'waits',
            label: t('incident_desk.filter.waits'),
            options: [
                { value: '1', label: t('incident_desk.filter.waits_yes') },
            ],
        },
    ];

    return (
        <Frame
            title={t('incident_desk.title')}
            description={t('incident_desk.description')}
            actions={
                newUrl === null ? undefined : (
                    <Button asChild variant="secondary" className="self-start">
                        <Link href={newUrl}>{t('incident_desk.new')}</Link>
                    </Button>
                )
            }
        >
            <AdminCard>
                <DataTable
                    prop="incidents"
                    data={incidents}
                    columns={columns}
                    filters={filters}
                    caption={t('incident_desk.list')}
                    captionHidden
                    getRowId={(row) => row.id}
                    empty={{
                        title: t('incident_desk.empty.title'),
                        message: t('incident_desk.empty.message'),
                    }}
                />
            </AdminCard>
        </Frame>
    );
}
