// Sample menu trees of the gallery and the layout demo pages, after Figma 163:3225 (admin),
// DC-04 (console), WB-17 (patient web) and AD-64 (health worker). Each module WP brings its real
// menu with real routes; the words already live in `nav.*` (admin: `admin_nav.*`; the real admin
// menu is the registry `kit/navigation/admin-nav.ts`).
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
    { key: 'home', labelKey: 'admin_nav.home', icon: House, href: '/admin' },
    {
        key: 'operations',
        labelKey: 'admin_nav.operations',
        icon: Users,
        children: [
            {
                key: 'patients',
                labelKey: 'admin_nav.patients',
                permission: 'operations.view',
                children: [
                    {
                        key: 'patients-all',
                        labelKey: 'admin_nav.patients_all',
                        href: '/admin/patients',
                    },
                    {
                        key: 'patients-duplicates',
                        labelKey: 'admin_nav.patients_duplicates',
                        href: '/admin/patients/duplicates',
                    },
                ],
            },
            {
                key: 'doctors',
                labelKey: 'admin_nav.doctors',
                permission: 'operations.view',
                children: [
                    {
                        key: 'applications',
                        labelKey: 'admin_nav.applications',
                        href: '/admin/doctors/applications',
                        count: 3,
                    },
                    {
                        key: 'doctors-list',
                        labelKey: 'admin_nav.doctors_list',
                        href: '/admin/doctors',
                    },
                    {
                        key: 'specialities',
                        labelKey: 'admin_nav.specialities',
                        href: '/admin/doctors/specialities',
                    },
                    {
                        key: 'roster',
                        labelKey: 'admin_nav.roster',
                        href: '/admin/roster',
                    },
                ],
            },
            {
                key: 'consults',
                labelKey: 'admin_nav.consults',
                href: '/admin/consults',
                permission: 'operations.view',
            },
            {
                key: 'support',
                labelKey: 'admin_nav.support',
                href: '/admin/support',
                permission: 'operations.view',
                count: 5,
            },
            {
                key: 'recordings',
                labelKey: 'admin_nav.recordings',
                href: '/admin/recordings',
                permission: 'operations.view',
            },
            {
                key: 'fraud',
                labelKey: 'admin_nav.fraud',
                href: '/admin/fraud',
                permission: 'operations.view',
            },
        ],
    },
    {
        key: 'clinical',
        labelKey: 'admin_nav.clinical',
        icon: Stethoscope,
        children: [
            {
                key: 'incidents',
                labelKey: 'admin_nav.incidents',
                href: '/admin/incidents',
                permission: 'clinical.view',
            },
            {
                key: 'emergency-access',
                labelKey: 'admin_nav.emergency_access',
                href: '/admin/emergency-access',
                permission: 'clinical.view',
            },
        ],
    },
    {
        key: 'finance',
        labelKey: 'admin_nav.finance',
        icon: Wallet,
        children: [
            {
                key: 'payouts',
                labelKey: 'admin_nav.payouts',
                href: '/admin/finance/payouts',
                permission: 'finance.view',
            },
            {
                key: 'refunds',
                labelKey: 'admin_nav.refunds',
                href: '/admin/finance/refunds',
                permission: 'finance.view',
            },
            {
                key: 'ledger',
                labelKey: 'admin_nav.ledger',
                href: '/admin/finance/ledger',
                permission: 'finance.view',
            },
        ],
    },
    {
        key: 'services',
        labelKey: 'admin_nav.services',
        icon: Gift,
        children: [
            {
                key: 'partners',
                labelKey: 'admin_nav.partners',
                href: '/admin/partners',
                permission: 'services.view',
            },
            {
                key: 'perks',
                labelKey: 'admin_nav.perks',
                href: '/admin/perks',
                permission: 'services.view',
            },
        ],
    },
    {
        key: 'content',
        labelKey: 'admin_nav.content',
        icon: FileText,
        children: [
            {
                key: 'pages',
                labelKey: 'admin_nav.pages',
                href: '/admin/pages',
                permission: 'content.view',
            },
            {
                key: 'videos',
                labelKey: 'admin_nav.videos',
                href: '/admin/videos',
                permission: 'content.view',
            },
        ],
    },
    {
        key: 'settings',
        labelKey: 'admin_nav.settings',
        icon: Settings,
        children: [
            {
                key: 'brand',
                labelKey: 'admin_nav.brand',
                href: '/admin/settings/brand',
                permission: 'settings.view',
            },
            {
                key: 'rules',
                labelKey: 'admin_nav.rules',
                href: '/admin/settings/rules',
                permission: 'settings.view',
            },
            {
                key: 'roles',
                labelKey: 'admin_nav.roles',
                href: '/admin/roles',
                permission: 'settings.view',
            },
        ],
    },
    {
        key: 'reports',
        labelKey: 'admin_nav.reports',
        icon: ChartColumn,
        children: [
            {
                key: 'reports-all',
                labelKey: 'admin_nav.reports',
                href: '/admin/reports',
                permission: 'reports.view',
            },
            {
                key: 'audit',
                labelKey: 'admin_nav.audit',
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
