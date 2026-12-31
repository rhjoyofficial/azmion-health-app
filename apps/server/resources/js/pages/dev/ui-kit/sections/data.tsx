// Gallery section of group T: DataTable (filled, loading, empty, cursor, selection), Pagination,
// FilterBar, BulkActionBar, AuditTrail (filled, loading, empty, error) and the display helpers.
// The live table reads the `demoTable` prop (setting_definitions through the real ListQuery, added
// by the lead in UiKitController, see ../data-demo.php.txt); until then it shows a sample envelope.
import { usePage } from '@inertiajs/react';
import { Bell, FileText, Globe } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { RefundLine } from '@/kit/booking/refund-line';
import { AuditTrail } from '@/kit/data/audit-trail';
import type { AuditEntry } from '@/kit/data/audit-trail';
import { BulkActionBar } from '@/kit/data/bulk-action-bar';
import { DataTable } from '@/kit/data/data-table';
import type { Column, FilterDef } from '@/kit/data/data-table';
import type { Paginated } from '@/kit/data/list-query';
import { Pagination } from '@/kit/data/pagination';
import { Avatar } from '@/kit/display/avatar';
import { Disclosure } from '@/kit/display/disclosure';
import { DoctorCard } from '@/kit/display/doctor-card';
import type { DoctorCardData } from '@/kit/display/doctor-card';
import { DraftMark } from '@/kit/display/draft-mark';
import { ListItem } from '@/kit/display/list-item';
import { StatTile } from '@/kit/display/stat-tile';
import { Stars } from '@/kit/reviews/stars';
import { StatusBadge } from '@/kit/display/status-badge';
import { DateText, MoneyText, NumberText } from '@/kit/display/text';
import { Timeline, TimelineItem } from '@/kit/display/timeline';
import { PlayRefused, VideoPlayer } from '@/kit/media';

type Consult = {
    id: string;
    patient: string;
    phone: string;
    status: string;
    at: string;
    fee: number;
};

type Definition = {
    key: string;
    group: string;
    type: string;
    takes_effect: string;
    is_sensitive: boolean;
};

const consults: Consult[] = [
    {
        id: 'c1',
        patient: 'Farid Ahmed (Sample)',
        phone: '01711-000000',
        status: 'completed',
        at: '2026-12-05T04:30:00Z',
        fee: 300,
    },
    {
        id: 'c2',
        patient: 'Rahima Begum (Sample)',
        phone: '01711-000001',
        status: 'upcoming',
        at: '2026-12-06T09:00:00Z',
        fee: 500,
    },
    {
        id: 'c3',
        patient: 'Karim Mia (Sample)',
        phone: '01711-000002',
        status: 'cancelled',
        at: '2026-12-06T10:15:00Z',
        fee: 0,
    },
    {
        id: 'c4',
        patient: 'Sadia Islam (Sample)',
        phone: '01711-000003',
        status: 'refunded',
        at: '2026-12-07T12:45:00Z',
        fee: 1250,
    },
];

const sampleDoctor: DoctorCardData = {
    id: 'd1',
    name: 'Rahima Akter (Sample)',
    title: 'Dr.',
    photoUrl: null,
    photoSmallUrl: null,
    specialities: ['Medicine', 'Cardiology'],
    qualificationLine: 'MBBS, FCPS (Medicine)',
    bmdcNumber: 'SAMPLE-A-00001',
    languages: ['bn', 'en'],
    feeFromTaka: 1200,
    nextFreeAt: '2027-01-15T09:30:00Z',
    isSample: true,
};

const consultColumns: Column<Consult>[] = [
    {
        key: 'patient',
        header: 'Patient',
        cell: (row) => (
            <span className="inline-flex items-center gap-2">
                <Avatar name={row.patient} size="s" />
                {row.patient}
            </span>
        ),
        sortKey: 'patient',
        priority: 1,
    },
    { key: 'phone', header: 'Phone', cell: (row) => row.phone },
    {
        key: 'status',
        header: 'Status',
        cell: (row) => <StatusBadge status={row.status} />,
        priority: 2,
    },
    {
        key: 'at',
        header: 'Date',
        cell: (row) => <DateText value={row.at} mode="datetime" />,
        sortKey: 'at',
        priority: 3,
    },
    {
        key: 'fee',
        header: 'Amount',
        cell: (row) => <MoneyText taka={row.fee} />,
        sortKey: 'fee',
        align: 'end',
    },
];

const consultFilters: FilterDef[] = [
    { kind: 'search', name: 'q', label: 'Search by name, phone or ID' },
    {
        kind: 'chips',
        name: 'when',
        label: 'When',
        options: [
            { value: 'today', label: 'Today' },
            { value: 'week', label: 'This week' },
        ],
    },
    {
        kind: 'select',
        name: 'status',
        label: 'Status',
        options: [
            { value: 'completed', label: 'Completed' },
            { value: 'refunded', label: 'Refunded' },
        ],
    },
];

const definitionColumns: Column<Definition>[] = [
    {
        key: 'key',
        header: 'Key',
        cell: (row) => <span className="font-mono">{row.key}</span>,
        sortKey: 'key',
        priority: 1,
    },
    {
        key: 'group',
        header: 'Group',
        cell: (row) => row.group,
        sortKey: 'group',
        priority: 2,
    },
    {
        key: 'type',
        header: 'Type',
        cell: (row) => row.type,
        sortKey: 'type',
        priority: 3,
    },
    {
        key: 'takes_effect',
        header: 'Takes effect',
        cell: (row) => row.takes_effect,
    },
];

const definitionFilters: FilterDef[] = [
    { kind: 'search', name: 'q', label: 'Search keys' },
    {
        kind: 'select',
        name: 'type',
        label: 'Type',
        options: ['bool', 'int', 'money_taka', 'text', 'enum', 'duration'].map(
            (value) => ({ value, label: value }),
        ),
    },
];

const sampleEnvelope: Paginated<Consult> = {
    data: consults,
    meta: { page: 1, limit: 20, total: 248, last_page: 13 },
    links: {},
};

const cursorEnvelope: Paginated<Consult> = {
    data: consults.slice(0, 2),
    meta: { limit: 2, has_more: true, next_cursor: 'sample' },
    links: { next: null },
};

const emptyEnvelope: Paginated<Consult> = {
    data: [],
    meta: { page: 1, limit: 20, total: 0, last_page: 1 },
    links: {},
};

const auditEntries: Paginated<AuditEntry> = {
    data: [
        {
            id: 'a3',
            occurred_at: '2026-12-13T08:12:00.000Z',
            action: 'booking.cancelled',
            actor: { kind: 'user', label: '7f3k29qd', role: 'caregiver' },
            acting_for: '0194b3a0-0000-7000-8000-00000000a1b2',
            reason: 'Patient asked to move the call',
            changes: [
                {
                    field: 'status',
                    kind: 'clear',
                    before: 'confirmed',
                    after: 'cancelled',
                },
                { field: 'fee_taka', kind: 'clear', before: 500, after: 0 },
                { field: 'phone', kind: 'hidden', before: null, after: null },
            ],
        },
        {
            id: 'a2',
            occurred_at: '2026-12-12T15:40:00.000Z',
            action: 'booking.paid',
            actor: { kind: 'user', label: '2c9e0a41', role: 'patient' },
            acting_for: null,
            reason: null,
            changes: [
                { field: 'is_paid', kind: 'clear', before: false, after: true },
            ],
        },
        {
            id: 'a1',
            occurred_at: '2026-12-12T15:38:00.000Z',
            action: 'booking.created',
            actor: { kind: 'system', label: null, role: null },
            acting_for: null,
            reason: null,
            changes: [],
        },
    ],
    meta: { limit: 20, has_more: true, next_cursor: 'sample' },
    links: { next: null },
};

const emptyAudit: Paginated<AuditEntry> = {
    data: [],
    meta: { limit: 20, has_more: false, next_cursor: null },
    links: {},
};

const actionWords: Record<string, string> = {
    'booking.cancelled': 'Booking cancelled',
    'booking.paid': 'Booking paid',
    'booking.created': 'Booking made',
};

function Row({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-3 border-b border-border-default py-5">
            <h3 className="text-overline text-text-secondary">{title}</h3>
            <div className="flex flex-col gap-3">{children}</div>
        </div>
    );
}

export default function DataSection() {
    const { props } = usePage<{ demoTable?: Paginated<Definition> }>();
    const [selected, setSelected] = useState<string[]>(['c2']);
    const [page, setPage] = useState(2);
    const [limit, setLimit] = useState(20);

    return (
        <div className="flex flex-col">
            <Row title="DataTable: live over setting_definitions (server sort, filter, pages)">
                {props.demoTable ? (
                    <DataTable
                        prop="demoTable"
                        data={props.demoTable}
                        columns={definitionColumns}
                        caption="Setting definitions"
                        getRowId={(row) => row.key}
                        filters={definitionFilters}
                    />
                ) : (
                    <p className="text-body text-text-secondary">
                        The lead adds the demoTable prop at integration
                        (data-demo.php.txt). Sample tables below.
                    </p>
                )}
            </Row>
            <Row title="DataTable: filled, filters, selection, bulk actions, export, disabled row">
                <DataTable
                    prop="demoItems"
                    data={sampleEnvelope}
                    columns={consultColumns}
                    caption="Consults"
                    getRowId={(row) => row.id}
                    rowLabel={(row) => row.patient}
                    filters={consultFilters}
                    isRowDisabled={(row) => row.status === 'cancelled'}
                    selection={{
                        selected,
                        onChange: setSelected,
                        actions: (
                            <>
                                <Button variant="secondary" size="sm">
                                    Mark reviewed
                                </Button>
                                <Button variant="danger" size="sm">
                                    Suspend
                                </Button>
                            </>
                        ),
                    }}
                    exportHref="#export"
                />
            </Row>
            <Row title="DataTable: cursor list (Load more)">
                <DataTable
                    prop="demoCursor"
                    data={cursorEnvelope}
                    columns={consultColumns}
                    caption="Recent consults"
                    getRowId={(row) => row.id}
                />
            </Row>
            <Row title="DataTable: loading and empty">
                <DataTable
                    prop="demoLoading"
                    data={undefined}
                    columns={consultColumns}
                    caption="Consults (loading)"
                    getRowId={(row) => row.id}
                />
                <DataTable
                    prop="demoEmpty"
                    data={emptyEnvelope}
                    columns={consultColumns}
                    caption="Consults (empty)"
                    getRowId={(row) => row.id}
                />
            </Row>
            <Row title="Pagination and BulkActionBar">
                <div className="rounded-md border border-border-default bg-surface-card">
                    <Pagination
                        meta={{
                            page,
                            limit,
                            total: 248,
                            last_page: Math.ceil(248 / limit),
                        }}
                        onPage={setPage}
                        onLimit={(size) => {
                            setLimit(size);
                            setPage(1);
                        }}
                    />
                </div>
                <BulkActionBar count={3} onClear={() => undefined}>
                    <Button variant="secondary" size="sm">
                        Export CSV
                    </Button>
                </BulkActionBar>
            </Row>
            <Row title="AuditTrail: filled, loading, empty, error">
                <div className="grid gap-6 lg:grid-cols-2">
                    <AuditTrail
                        prop="demoAudit"
                        data={auditEntries}
                        actionLabel={(action) => actionWords[action] ?? action}
                        fieldLabel={(field) =>
                            field === 'fee_taka' ? 'Fee' : field
                        }
                    />
                    <div className="flex flex-col gap-6">
                        <AuditTrail
                            prop="demoAuditLoading"
                            data={undefined}
                            title="History (loading)"
                        />
                        <AuditTrail
                            prop="demoAuditEmpty"
                            data={emptyAudit}
                            title="History (empty)"
                        />
                        <AuditTrail
                            prop="demoAuditError"
                            data={null}
                            title="History (error)"
                        />
                    </div>
                </div>
            </Row>
            <Row title="MoneyText, NumberText, DateText, StatusBadge, DraftMark">
                <p className="flex flex-wrap items-center gap-4 text-body text-text-primary">
                    <MoneyText taka={1250000} />
                    <NumberText value={9876543} />
                    <DateText value="2027-01-15T14:05:00Z" />
                    <DateText value="2027-01-15T14:05:00Z" mode="datetime" />
                    {[
                        'completed',
                        'pending',
                        'upcoming',
                        'draft',
                        'refunded',
                        'suspended',
                        'cancelled',
                        'failed',
                    ].map((status) => (
                        <StatusBadge key={status} status={status} />
                    ))}
                    <DraftMark />
                </p>
            </Row>
            <Row title="Avatar S, M, L">
                <div className="flex items-center gap-3">
                    <Avatar name="Sadia Islam" size="s" />
                    <Avatar name="Sadia Islam" size="m" />
                    <Avatar name="Sadia Islam" size="l" />
                    <Avatar name="রহিমা বেগম" size="l" />
                </div>
            </Row>
            <Row title="DoctorCard: full, linked with a button, nothing optional">
                <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-3">
                    <DoctorCard doctor={sampleDoctor} headingLevel={4} />
                    <DoctorCard
                        doctor={sampleDoctor}
                        headingLevel={4}
                        href="#doctor"
                        actions={<Button size="sm">Book</Button>}
                    />
                    <DoctorCard
                        doctor={{
                            ...sampleDoctor,
                            title: null,
                            specialities: [],
                            qualificationLine: null,
                            languages: [],
                            feeFromTaka: null,
                            nextFreeAt: null,
                        }}
                        headingLevel={4}
                    />
                </div>
            </Row>
            <Row title="VideoPlayer: before the press; no address here, so a press shows the refusal">
                <div className="grid gap-4 md:grid-cols-2">
                    <VideoPlayer
                        title="Sample: what diabetes is"
                        seconds={245}
                        poster={null}
                        bytes={{ standard: 56_250_000, lowData: 6_750_000 }}
                        onAsk={() => Promise.reject(new PlayRefused(0))}
                        allHref="#videos"
                    />
                    <VideoPlayer
                        title="Sample: a video that was taken off"
                        seconds={3725}
                        poster={null}
                        bytes={{ standard: 840_000_000, lowData: 101_000_000 }}
                        onAsk={() => Promise.reject(new PlayRefused(404))}
                        allHref="#videos"
                    />
                </div>
            </Row>
            <Row title="Disclosure: closed, open">
                <div className="max-w-xl">
                    <Disclosure
                        title="How do I join a video call?"
                        headingLevel={4}
                    >
                        Open the consult and press the green button.
                    </Disclosure>
                    <Disclosure
                        title="Can I see the same doctor again?"
                        headingLevel={4}
                        defaultOpen
                    >
                        Yes. Open an old consult and choose the doctor.
                    </Disclosure>
                </div>
            </Row>
            <Row title="ListItem: navigation, value, two-line">
                <ul className="max-w-sm rounded-md border border-border-default bg-surface-card p-1">
                    <ListItem
                        title="Health records"
                        icon={FileText}
                        href="#records"
                    />
                    <ListItem
                        title="Language"
                        icon={Globe}
                        value="Bangla"
                        onClick={() => undefined}
                    />
                    <ListItem
                        title="Reminders"
                        icon={Bell}
                        subtitle="Dr. Sadia Islam (Sample), General physician"
                        onClick={() => undefined}
                    />
                </ul>
            </Row>
            <Row title="TimelineItem: done, current, upcoming">
                <Timeline label="Progress" className="max-w-sm">
                    <TimelineItem
                        state="done"
                        title="Booked and paid"
                        meta={
                            <DateText
                                value="2026-12-05T03:10:00Z"
                                mode="datetime"
                            />
                        }
                    />
                    <TimelineItem
                        state="current"
                        title="Waiting for the doctor"
                        meta="You are number 3 in the queue"
                    />
                    <TimelineItem
                        state="upcoming"
                        title="Prescription"
                        meta="After the call"
                        last
                    />
                </Timeline>
            </Row>
            <Row title="Stars: a picture beside a number in words">
                <div className="flex flex-col gap-2">
                    {[5, 3, 1].map((count) => (
                        <span key={count} className="flex items-center gap-3">
                            <Stars count={count} />
                            {count} of 5
                        </span>
                    ))}
                </div>
            </Row>
            <Row title="StatTile: up, down, flat">
                <div className="grid max-w-3xl gap-3 sm:grid-cols-3">
                    <StatTile
                        label="Consults today"
                        value={128}
                        delta="+12% vs last week"
                        trend="up"
                    />
                    <StatTile
                        label="Refunds"
                        value={<MoneyText taka={3500} />}
                        delta="+12% vs last week"
                        trend="down"
                    />
                    <StatTile
                        label="Doctors on duty"
                        value={9}
                        delta="Same as last week"
                        trend="flat"
                    />
                </div>
            </Row>
            <Row title="RefundLine: a part, all, nothing, not sure yet">
                <div className="grid max-w-3xl gap-5 sm:grid-cols-2">
                    {[600, 1200, 0, null].map((taka) => (
                        <RefundLine
                            key={String(taka)}
                            feeTaka={1200}
                            refund={{
                                state:
                                    taka === null
                                        ? 'second_person'
                                        : taka === 0
                                          ? 'nothing'
                                          : 'on_its_way',
                                taka,
                                walletTaka: 0,
                                nettedTaka: 0,
                                reason: 'patient_cancel',
                                decidedAt: '2027-01-15T06:00:00Z',
                            }}
                        />
                    ))}
                </div>
            </Row>
        </div>
    );
}
