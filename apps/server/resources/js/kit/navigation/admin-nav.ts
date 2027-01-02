// The ONE menu tree of the admin panel (shared base of WP-08 and WP-09; plan-WP-09 decision 46,
// CR-15: group > item > sub-item). Every item names its words (`admin_nav.*`), its page and the
// permission key(s) that show it: the sidebar shows an item when `auth.permissions` holds ANY ONE
// of its keys, and a group when one of its items shows. Hiding is display only; the server
// authorises every route.
//
// How to add a page (each work package adds its own, in its own block, under the right group):
// 1. the item here: `key` (unique in the tree), `labelKey`, `href` (the literal path of a GET route
//    on the admin surface), `permissions` (the key its route asks for with `can:`; an item with
//    more than one key only on a route with `can_any:` of exactly those keys);
// 2. its words in lang/json/admin_nav/bn.json and en.json;
// 3. its line in ADMIN_NAV_LEAVES of tests/Feature/Admin/AdminNavTest.php.
// That test reads this file as text, so the tree below must stay plain data: strings in single
// quotes, numbers, icon names, lists and objects. No calls, no spreads, no conditions. The list
// is the last statement of the file (only white space and line comments after it), and its name
// appears once, in its own line: nothing in this file changes the list after it is written.
import {
    ChartColumn,
    FileText,
    Gift,
    House,
    Settings,
    ShieldCheck,
    Stethoscope,
    Users,
    Wallet,
} from 'lucide-react';
import type { NavNode } from './nav-tree';

export const adminNav: NavNode[] = [
    {
        key: 'home',
        labelKey: 'admin_nav.home',
        icon: House,
        href: '/admin',
        permissions: ['foundation.menus.read_own'],
    },
    {
        key: 'operations',
        labelKey: 'admin_nav.operations',
        icon: Users,
        children: [
            // WP-22: a partner sees the orders that were sent to it (AD-62).
            {
                key: 'partner-orders',
                labelKey: 'admin_nav.partner_orders',
                href: '/admin/partner/orders',
                permissions: ['services.partner_orders.manage'],
            },
            // WP-22: the partners themselves (AD-47).
            {
                key: 'partners',
                labelKey: 'admin_nav.partners',
                href: '/admin/partners',
                permissions: ['services.partners.manage'],
            },
            // WP-22b: all orders at the partners (AD-49); finance sees their money.
            {
                key: 'service-orders',
                labelKey: 'admin_nav.service_orders',
                href: '/admin/service-orders',
                permissions: ['services.orders.track'],
            },
            // WP-12: the bookings (AD-15).
            {
                key: 'bookings',
                labelKey: 'admin_nav.bookings',
                href: '/admin/bookings',
                permissions: ['booking.bookings.read_office'],
            },
            // WP-24c: a health worker beside a patient (AD-64).
            {
                key: 'help-patients',
                labelKey: 'admin_nav.help_patients',
                href: '/hw',
                permissions: ['accounts.assist.lookup_phone'],
            },
            // WP-16: the calls of a day, and the consults that wait for a word of the office.
            {
                key: 'consults',
                labelKey: 'admin_nav.consults',
                href: '/admin/consults',
                permissions: ['calls.quality.read'],
            },
            {
                key: 'consults-waiting',
                labelKey: 'admin_nav.consults_waiting',
                href: '/admin/consults/waiting',
                permissions: ['booking.no_shows.override'],
            },
            // WP-15b: what people wrote to us (AD-17) and whom to call (AD-18).
            {
                key: 'support',
                labelKey: 'admin_nav.support',
                href: '/admin/support',
                permissions: ['support.chat.answer'],
            },
            {
                key: 'complaints',
                labelKey: 'admin_nav.complaints',
                href: '/admin/complaints',
                permissions: ['support.complaints.handle'],
            },
            // WP-15c: reviews before they are public, and what doctors told us about consults.
            {
                key: 'reviews',
                labelKey: 'admin_nav.reviews',
                href: '/admin/reviews',
                permissions: ['support.reviews.moderate'],
            },
            {
                key: 'consult-notes',
                labelKey: 'admin_nav.consult_notes',
                href: '/admin/consult-notes',
                permissions: ['support.complaints.handle'],
            },
            {
                key: 'contact',
                labelKey: 'admin_nav.contact',
                href: '/admin/support/contact',
                permissions: [
                    'support.chat.answer',
                    'support.complaints.handle',
                ],
            },
            {
                key: 'support-tasks',
                labelKey: 'admin_nav.support_tasks',
                href: '/admin/support/tasks',
                permissions: ['support.call_tasks.work'],
            },
            // WP-08: the patient side of operations (AD-09, the moves of a lost number, AD-23, legal holds).
            {
                key: 'patient-lookup',
                labelKey: 'admin_nav.patient_lookup',
                href: '/admin/accounts',
                permissions: ['accounts.patient_lookup'],
            },
            {
                key: 'phone-moves',
                labelKey: 'admin_nav.phone_moves',
                href: '/admin/phone-moves',
                permissions: ['accounts.phone_move.approve'],
            },
            {
                key: 'data-requests',
                labelKey: 'admin_nav.data_requests',
                href: '/admin/data-requests',
                permissions: ['accounts.data_rights.process'],
            },
            {
                key: 'legal-holds',
                labelKey: 'admin_nav.legal_holds',
                href: '/admin/legal-holds',
                permissions: ['foundation.legal_holds.manage'],
            },
            // WP-16: what becomes of the recordings of calls.
            {
                key: 'recording-rules',
                labelKey: 'admin_nav.recording_rules',
                href: '/admin/recording-rules',
                permissions: ['calls.recording_mode.change'],
            },
            {
                key: 'recording-requests',
                labelKey: 'admin_nav.recording_requests',
                href: '/admin/recording-requests',
                permissions: [
                    'calls.recording_requests.approve',
                    'calls.recording_requests.deliver',
                ],
            },
            {
                key: 'quality-reviews',
                labelKey: 'admin_nav.quality_reviews',
                href: '/admin/quality-reviews',
                permissions: ['admin.quality_review.run'],
            },
            // WP-19: what a doctor on duty opened without a yes (AD-30).
            {
                key: 'emergency-access',
                labelKey: 'admin_nav.emergency_access',
                href: '/admin/emergency-access',
                permissions: ['foundation.emergency_access.review'],
            },
            // WP-24: looking into them (AD-29).
            {
                key: 'incidents',
                labelKey: 'admin_nav.incidents',
                href: '/admin/incidents',
                permissions: ['admin.incidents.investigate'],
            },
            {
                key: 'incident',
                labelKey: 'admin_nav.incident',
                href: '/admin/incidents/new',
                permissions: ['admin.incidents.report'],
            },
            // WP-11 group B: the applications (AD-10) and the doctors (AD-12; any key that opens one of its tabs).
            {
                key: 'doctor-applications',
                labelKey: 'admin_nav.doctor_applications',
                href: '/admin/doctor-applications',
                permissions: ['doctors.applications.decide'],
            },
            {
                key: 'doctors',
                labelKey: 'admin_nav.doctors',
                href: '/admin/doctors',
                permissions: [
                    'doctors.applications.decide',
                    'doctors.doctors.suspend',
                    'doctors.credentials.approve',
                    'doctors.schedules.edit_any',
                    'doctors.roster.manage',
                    'payments.settings.change',
                    'foundation.roles.manage',
                ],
            },
            // WP-11 group C: departments, specialities and their fees (AD-13; either key, the route's can_any).
            {
                key: 'specialities',
                labelKey: 'admin_nav.specialities_fees',
                href: '/admin/specialities',
                permissions: [
                    'doctors.specialities.manage',
                    'payments.settings.change',
                ],
            },
            // WP-11 (group E1): the duty roster, planned by OPS, ML and ADM.
            {
                key: 'duty-roster',
                labelKey: 'admin_nav.duty_roster',
                href: '/admin/roster',
                permissions: ['doctors.roster.manage'],
            },
        ],
    },
    {
        key: 'clinical',
        labelKey: 'admin_nav.clinical',
        icon: Stethoscope,
        children: [
            // WP-17 (plan-WP-17 decision 10): what a medicine holds, and what is never given by telemedicine.
            {
                key: 'medicine-contents',
                labelKey: 'admin_nav.medicine_contents',
                href: '/admin/contents',
                permissions: ['prescriptions.medicine_rules.edit'],
            },
            // WP-09 (plan-WP-09 decision 46): the clinical rule data, read by OPS, CE, ML and ADM.
            {
                key: 'medicine-rules',
                labelKey: 'admin_nav.medicine_rules',
                href: '/admin/rule-data/medicine-rules',
                permissions: ['admin.clinical_rules.read'],
            },
            {
                key: 'danger-signs',
                labelKey: 'admin_nav.danger_signs',
                href: '/admin/rule-data/danger-signs',
                permissions: ['admin.clinical_rules.read'],
            },
            {
                key: 'critical-values',
                labelKey: 'admin_nav.critical_values',
                href: '/admin/rule-data/critical-values',
                permissions: ['admin.clinical_rules.read'],
            },
            // WP-21: the approved texts of the patient helper.
            {
                key: 'helper-topics',
                labelKey: 'admin_nav.helper_topics',
                href: '/admin/rule-data/helper-topics',
                permissions: ['admin.clinical_rules.read'],
            },
            {
                key: 'medicine-explanations',
                labelKey: 'admin_nav.medicine_explanations',
                href: '/admin/rule-data/medicine-explanations',
                permissions: ['admin.clinical_rules.read'],
            },
        ],
    },
    {
        key: 'finance',
        labelKey: 'admin_nav.finance',
        icon: Wallet,
        children: [
            // WP-13: payments, refunds and what waits for a second person.
            {
                key: 'money',
                labelKey: 'admin_nav.money',
                href: '/admin/money',
                permissions: ['payments.ledger.read'],
            },
            // WP-13a: the receipts, invoices and credit notes.
            {
                key: 'money-papers',
                labelKey: 'admin_nav.money_papers',
                href: '/admin/money/papers',
                permissions: ['payments.ledger.read'],
            },
        ],
    },
    {
        key: 'services',
        labelKey: 'admin_nav.services',
        icon: Gift,
        children: [
            // WP-14a: discount codes, loyalty steps and the tiers of the shop.
            {
                key: 'perks',
                labelKey: 'admin_nav.perks',
                href: '/admin/perks/coupons',
                permissions: ['perks.settings.manage'],
            },
        ],
    },
    {
        key: 'content',
        labelKey: 'admin_nav.content',
        icon: FileText,
        children: [
            // WP-09: the website pages and the blog (AD-39, AD-40).
            {
                key: 'pages',
                labelKey: 'admin_nav.pages',
                href: '/admin/cms/pages',
                permissions: ['admin.web_pages.edit'],
            },
            {
                key: 'blog',
                labelKey: 'admin_nav.blog',
                href: '/admin/cms/posts',
                permissions: ['admin.web_pages.edit'],
            },
            // WP-10 (decision 22a): the topics a blog post can have.
            {
                key: 'blog-topics',
                labelKey: 'admin_nav.blog_topics',
                href: '/admin/cms/topics',
                permissions: ['admin.web_pages.edit'],
            },
            // WP-23: the health videos (AD-67) and the approval (AD-69, with the number that waits). The first page leads on to
            // the topics (AD-71).
            {
                key: 'videos',
                labelKey: 'admin_nav.videos',
                href: '/admin/videos',
                permissions: ['education.reports.read'],
            },
            {
                key: 'video-reviews',
                labelKey: 'admin_nav.video_reviews',
                href: '/admin/videos/review',
                permissions: ['education.doctor_videos.decide'],
            },
            // WP-23b: what viewers report, with the number of videos that wait for an answer.
            {
                key: 'video-reports',
                labelKey: 'admin_nav.video_reports',
                href: '/admin/videos/reports',
                permissions: ['education.reports.read'],
            },
            // WP-08: the consent texts and their versions (AD-36).
            {
                key: 'consent-texts',
                labelKey: 'admin_nav.consent_texts',
                href: '/admin/consent-texts',
                permissions: ['accounts.consent_texts.publish'],
            },
            // WP-15: the texts of our messages (AD-37).
            {
                key: 'message-texts',
                labelKey: 'admin_nav.message_texts',
                href: '/admin/message-texts',
                permissions: ['support.templates.edit'],
            },
        ],
    },
    {
        key: 'settings',
        labelKey: 'admin_nav.settings',
        icon: Settings,
        children: [
            // WP-09: every setting (any one of six keys, the route's can_any), roles, staff and the
            // changes that wait for a second admin, coverage areas, helplines and hospitals (AD-35
            // shows Settings), and the brand.
            {
                key: 'settings-all',
                labelKey: 'admin_nav.settings_all',
                href: '/admin/settings',
                permissions: [
                    'settings.edit',
                    'settings.edit_clinical',
                    'settings.edit_medical_lead',
                    'settings.edit_content',
                    'admin.settings.read_money',
                    'admin.settings.read_history',
                ],
            },
            // WP-20a: the AI (AD-31): is it there, its switches, what it did and cost.
            {
                key: 'ai',
                labelKey: 'admin_nav.ai',
                href: '/admin/ai',
                permissions: ['ai.switches.change', 'ai.usage.read'],
            },
            {
                key: 'roles',
                labelKey: 'admin_nav.roles',
                href: '/admin/roles',
                permissions: ['foundation.roles.manage'],
            },
            {
                key: 'staff',
                labelKey: 'admin_nav.staff',
                href: '/admin/staff',
                permissions: ['foundation.users.lock'],
            },
            {
                key: 'staff-approvals',
                labelKey: 'admin_nav.staff_approvals',
                href: '/admin/staff-approvals',
                permissions: ['foundation.roles.manage'],
            },
            {
                key: 'areas',
                labelKey: 'admin_nav.areas',
                href: '/admin/areas',
                permissions: ['admin.areas.manage'],
            },
            // WP-15b: who is woken by a danger word (plan-WP-15 decision 34).
            {
                key: 'alarm-phones',
                labelKey: 'admin_nav.alarm_phones',
                href: '/admin/support/alarm-phones',
                permissions: ['settings.edit'],
            },
            {
                key: 'helplines',
                labelKey: 'admin_nav.helplines',
                href: '/admin/rule-data/helplines',
                permissions: ['admin.clinical_rules.read'],
            },
            {
                key: 'hospitals',
                labelKey: 'admin_nav.hospitals',
                href: '/admin/rule-data/hospitals',
                permissions: ['admin.clinical_rules.read'],
            },
            {
                key: 'brand',
                labelKey: 'admin_nav.brand',
                href: '/admin/brand',
                permissions: ['admin.brand.set'],
            },
        ],
    },
    {
        key: 'reports',
        labelKey: 'admin_nav.reports',
        icon: ChartColumn,
        children: [
            // WP-24: the reports (AD-53, AD-55), and each of them as a file.
            {
                key: 'reports-run',
                labelKey: 'admin_nav.reports_run',
                href: '/admin/reports',
                permissions: ['admin.reports.run'],
            },
            {
                key: 'report-files',
                labelKey: 'admin_nav.report_files',
                href: '/admin/exports',
                permissions: ['admin.reports.export'],
            },
            // WP-08: the consent log (AD-57).
            {
                key: 'consent-log',
                labelKey: 'admin_nav.consent_log',
                href: '/admin/consent-log',
                permissions: ['accounts.consent_log.read'],
            },
            // WP-15: which message went, and what became of it.
            {
                key: 'message-log',
                labelKey: 'admin_nav.message_log',
                href: '/admin/message-log',
                permissions: ['support.message_log.read'],
            },
            // WP-26: our services and the backups (AD-59).
            {
                key: 'system',
                labelKey: 'admin_nav.system',
                href: '/admin/system',
                permissions: ['foundation.service_status.read'],
            },
            // WP-25: what was deleted after its time (AD-58).
            {
                key: 'deletions',
                labelKey: 'admin_nav.deletions',
                href: '/admin/deletions',
                permissions: ['foundation.backups.read_status'],
            },
            // WP-25: the list of misuse (AD-24).
            {
                key: 'fraud',
                labelKey: 'admin_nav.fraud',
                href: '/admin/fraud',
                permissions: ['foundation.fraud.work'],
            },
            // WP-24b: the audit log (AD-56), and who of the office looked at recordings.
            {
                key: 'audit-log',
                labelKey: 'admin_nav.audit_log',
                href: '/admin/audit',
                permissions: ['foundation.audit.read'],
            },
            {
                key: 'recording-views',
                labelKey: 'admin_nav.recording_views',
                href: '/admin/recording-views',
                permissions: ['foundation.audit.read'],
            },
        ],
    },
    {
        key: 'security',
        labelKey: 'admin_nav.security',
        icon: ShieldCheck,
        href: '/admin/settings/security',
        permissions: ['accounts.security.manage_own'],
    },
];
