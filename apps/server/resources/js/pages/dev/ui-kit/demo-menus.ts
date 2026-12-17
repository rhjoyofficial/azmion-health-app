// Sample menu trees of the gallery and the layout demo pages, after Figma 163:3225 (admin),
// DC-04 (console), WB-17 (patient web) and AD-64 (health worker). Each module WP brings its real
// menu with real routes; the words already live in `nav.*`.
import {
    ChartColumn,
    CalendarDays,
    CirclePlay,
    FileText,
    FolderHeart,
    Gift,
    House,
    Inbox,
    LifeBuoy,
    ListChecks,
    Pill,
    Settings,
    Stethoscope,
    UserPlus,
    UserRound,
    Users,
    Video,
    Wallet,
} from 'lucide-react';
import type { NavNode } from '@/kit/navigation/nav-tree';

export const adminMenu: NavNode[] = [
    { key: 'home', labelKey: 'nav.admin.home', icon: House, href: '/admin' },
    {
        key: 'operations',
        labelKey: 'nav.admin.operations',
        icon: Users,
        children: [
            {
                key: 'patients',
                labelKey: 'nav.admin.patients',
                permission: 'operations.view',
                children: [
                    {
                        key: 'patients-all',
                        labelKey: 'nav.admin.patients_all',
                        href: '/admin/patients',
                    },
                    {
                        key: 'patients-duplicates',
                        labelKey: 'nav.admin.patients_duplicates',
                        href: '/admin/patients/duplicates',
                    },
                ],
            },
            {
                key: 'doctors',
                labelKey: 'nav.admin.doctors',
                permission: 'operations.view',
                children: [
                    {
                        key: 'applications',
                        labelKey: 'nav.admin.applications',
                        href: '/admin/doctors/applications',
                        count: 3,
                    },
                    {
                        key: 'doctors-list',
                        labelKey: 'nav.admin.doctors_list',
                        href: '/admin/doctors',
                    },
                    {
                        key: 'specialities',
                        labelKey: 'nav.admin.specialities',
                        href: '/admin/doctors/specialities',
                    },
                    {
                        key: 'roster',
                        labelKey: 'nav.admin.roster',
                        href: '/admin/roster',
                    },
                ],
            },
            {
                key: 'consults',
                labelKey: 'nav.admin.consults',
                href: '/admin/consults',
                permission: 'operations.view',
            },
            {
                key: 'support',
                labelKey: 'nav.admin.support',
                href: '/admin/support',
                permission: 'operations.view',
                count: 5,
            },
            {
                key: 'recordings',
                labelKey: 'nav.admin.recordings',
                href: '/admin/recordings',
                permission: 'operations.view',
            },
            {
                key: 'fraud',
                labelKey: 'nav.admin.fraud',
                href: '/admin/fraud',
                permission: 'operations.view',
            },
        ],
    },
    {
        key: 'clinical',
        labelKey: 'nav.admin.clinical',
        icon: Stethoscope,
        children: [
            {
                key: 'incidents',
                labelKey: 'nav.admin.incidents',
                href: '/admin/incidents',
                permission: 'clinical.view',
            },
            {
                key: 'emergency-access',
                labelKey: 'nav.admin.emergency_access',
                href: '/admin/emergency-access',
                permission: 'clinical.view',
            },
        ],
    },
    {
        key: 'finance',
        labelKey: 'nav.admin.finance',
        icon: Wallet,
        children: [
            {
                key: 'payouts',
                labelKey: 'nav.admin.payouts',
                href: '/admin/finance/payouts',
                permission: 'finance.view',
            },
            {
                key: 'refunds',
                labelKey: 'nav.admin.refunds',
                href: '/admin/finance/refunds',
                permission: 'finance.view',
            },
            {
                key: 'ledger',
                labelKey: 'nav.admin.ledger',
                href: '/admin/finance/ledger',
                permission: 'finance.view',
            },
        ],
    },
    {
        key: 'services',
        labelKey: 'nav.admin.services',
        icon: Gift,
        children: [
            {
                key: 'partners',
                labelKey: 'nav.admin.partners',
                href: '/admin/partners',
                permission: 'services.view',
            },
            {
                key: 'perks',
                labelKey: 'nav.admin.perks',
                href: '/admin/perks',
                permission: 'services.view',
            },
        ],
    },
    {
        key: 'content',
        labelKey: 'nav.admin.content',
        icon: FileText,
        children: [
            {
                key: 'pages',
                labelKey: 'nav.admin.pages',
                href: '/admin/pages',
                permission: 'content.view',
            },
            {
                key: 'videos',
                labelKey: 'nav.admin.videos',
                href: '/admin/videos',
                permission: 'content.view',
            },
        ],
    },
    {
        key: 'settings',
        labelKey: 'nav.admin.settings',
        icon: Settings,
        children: [
            {
                key: 'brand',
                labelKey: 'nav.admin.brand',
                href: '/admin/settings/brand',
                permission: 'settings.view',
            },
            {
                key: 'rules',
                labelKey: 'nav.admin.rules',
                href: '/admin/settings/rules',
                permission: 'settings.view',
            },
            {
                key: 'roles',
                labelKey: 'nav.admin.roles',
                href: '/admin/roles',
                permission: 'settings.view',
            },
        ],
    },
    {
        key: 'reports',
        labelKey: 'nav.admin.reports',
        icon: ChartColumn,
        children: [
            {
                key: 'reports-all',
                labelKey: 'nav.admin.reports',
                href: '/admin/reports',
                permission: 'reports.view',
            },
            {
                key: 'audit',
                labelKey: 'nav.admin.audit',
                href: '/admin/audit',
                permission: 'reports.view',
            },
        ],
    },
];

export const adminPermissions = [
    'operations.view',
    'clinical.view',
    'finance.view',
    'services.view',
    'content.view',
    'settings.view',
    'reports.view',
];

export const financePermissions = ['finance.view', 'reports.view'];

export const consoleMenu: NavNode[] = [
    {
        key: 'today',
        labelKey: 'nav.console.today',
        icon: House,
        href: '/console',
    },
    {
        key: 'queue',
        labelKey: 'nav.console.queue',
        icon: Users,
        href: '/console/queue',
        count: 4,
    },
    {
        key: 'schedule',
        labelKey: 'nav.console.schedule',
        icon: CalendarDays,
        href: '/console/schedule',
    },
    {
        key: 'consults',
        labelKey: 'nav.console.consults',
        icon: Video,
        href: '/console/consults',
    },
    {
        key: 'prescriptions',
        labelKey: 'nav.console.prescriptions',
        icon: Pill,
        href: '/console/prescriptions',
    },
    {
        key: 'inbox',
        labelKey: 'nav.console.inbox',
        icon: Inbox,
        href: '/console/inbox',
        count: 4,
    },
    {
        key: 'videos',
        labelKey: 'nav.console.videos',
        icon: CirclePlay,
        href: '/console/videos',
    },
    {
        key: 'earnings',
        labelKey: 'nav.console.earnings',
        icon: Wallet,
        href: '/console/earnings',
    },
    {
        key: 'settings',
        labelKey: 'nav.console.settings',
        icon: Settings,
        href: '/console/settings',
    },
];

export const patientMenu: NavNode[] = [
    { key: 'home', labelKey: 'nav.patient.home', icon: House, href: '/me' },
    {
        key: 'book',
        labelKey: 'nav.patient.book',
        icon: Stethoscope,
        href: '/me/book',
    },
    {
        key: 'consults',
        labelKey: 'nav.patient.consults',
        icon: Video,
        href: '/me/consults',
    },
    {
        key: 'records',
        labelKey: 'nav.patient.records',
        icon: FolderHeart,
        children: [
            { key: 'vault', labelKey: 'nav.patient.vault', href: '/me/vault' },
            {
                key: 'prescriptions',
                labelKey: 'nav.patient.prescriptions',
                href: '/me/prescriptions',
            },
        ],
    },
    {
        key: 'videos',
        labelKey: 'nav.patient.videos',
        icon: CirclePlay,
        href: '/me/videos',
    },
    {
        key: 'account',
        labelKey: 'nav.patient.account',
        icon: UserRound,
        children: [
            {
                key: 'profile',
                labelKey: 'nav.patient.profile',
                href: '/me/profile',
            },
            {
                key: 'family',
                labelKey: 'nav.patient.family',
                href: '/me/family',
            },
            {
                key: 'settings',
                labelKey: 'nav.patient.settings',
                href: '/me/settings',
            },
        ],
    },
];

export const liteMenu: NavNode[] = [
    {
        key: 'assist',
        labelKey: 'nav.lite.assist',
        icon: Stethoscope,
        href: '/hw',
    },
    {
        key: 'sessions',
        labelKey: 'nav.lite.sessions',
        icon: ListChecks,
        href: '/hw/sessions',
    },
    {
        key: 'register',
        labelKey: 'nav.lite.register',
        icon: UserPlus,
        href: '/hw/register',
    },
    {
        key: 'help',
        labelKey: 'nav.lite.help',
        icon: LifeBuoy,
        href: '/hw/help',
    },
];
