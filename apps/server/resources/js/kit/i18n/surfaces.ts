// Which word files a page loads (plan-WP-10, lead decision K5): the files of its area only, so a patient on
// a phone does not download the words of the staff. surfaces.test.ts reads the source of every page: a page
// that uses a word of a file its area does not load fails there, and the message names the line to add here.
// No page of the website loads this file: work-areas.ts brings it. The area of a page stands in area-of-page.ts.
import siteWords from './site-words.json';

export { wordSurfaceOf } from './area-of-page';

export type WordSurface =
    | 'site'
    | 'patient'
    | 'patient_money'
    | 'patient_call'
    | 'patient_now'
    | 'patient_orders'
    | 'console'
    | 'console_call'
    | 'admin'
    | 'all';

/** The folders of lang/json each area loads. */
const WORDS_OF: Record<Exclude<WordSurface, 'all'>, readonly string[]> = {
    // The public website; the server's links name words of `nav` too.
    // In a file of its own: the server names the same files in the head of a page (Core\Ui\EarlyFiles).
    site: siteWords,
    patient: [
        'accounts',
        'accounts_errors',
        'auth',
        'auth_errors',
        'booking',
        'booking_find',
        'booking_mine',
        'booking_new_doctor',
        'booking_steps',
        'common',
        'complaints',
        'data',
        'feedback',
        'forms',
        'nav',
        'notices',
        'referrals',
        // WP-17: the prescriptions of a person.
        'rx_my',
        'rx_report',
        'support',
        'vault_pages',
    ],
    // The pages about money. In the list above, their words would make every page of a patient heavier.
    patient_money: [
        'accounts',
        'auth',
        'auth_errors',
        'booking_find',
        'booking_steps',
        'common',
        'data',
        'feedback',
        'forms',
        'nav',
        'notices',
        'payments',
    ],
    // "A doctor now".
    patient_now: [
        'accounts',
        'auth',
        'auth_errors',
        'booking',
        'booking_find',
        'booking_mine',
        'common',
        'data',
        'feedback',
        'forms',
        'nav',
        'notices',
        'queue',
    ],
    // Orders at partner labs and pharmacies.
    patient_orders: [
        'accounts',
        'auth',
        'auth_errors',
        'common',
        'data',
        'feedback',
        'forms',
        'nav',
        'notices',
        'services',
    ],
    // The page of a call: the first thing it needs is the line, so it carries few words (`forms` came with the papers), and no other page carries its own.
    patient_call: [
        'accounts',
        'auth',
        // The page where a guest types the code of an invitation.
        'auth_errors',
        'call',
        'common',
        'data',
        'feedback',
        'forms',
        'nav',
        'notices',
        'vault_pages',
    ],
    console_call: [
        'accounts',
        'auth',
        'call',
        'common',
        'console_vault',
        'data',
        'doctors',
        // The menu names the desk.
        'duty_desk',
        'feedback',
        'fees',
        'forms',
        'nav',
        'notices',
        'roster',
        // Why a photo or a PDF cannot be sent.
        'vault_pages',
    ],
    // Doctors.
    console: [
        'accounts',
        'admin_common',
        'admin_nav',
        'ai',
        'auth',
        'auth_errors',
        'booking',
        'booking_doctor_out',
        'booking_find',
        'booking_office',
        'common',
        'complaints',
        'complaints_desk',
        'console_vault',
        'console_videos',
        'data',
        'doctors',
        'duty_desk',
        'earnings',
        'feedback',
        'fees',
        'forms',
        'nav',
        'notices',
        'questions',
        'roster',
        'roster_swaps',
        // WP-17: the prescription of a consult, and one that a supervisor reads for the office.
        'rx_office',
        'rx_page',
        // WP-17: reports that patients sent after a consult.
        'rx_report',
        'schedule',
        // The player of a video.
        'site_videos',
        'support',
        'videos_common',
    ],
    // Staff. The names of settings and permissions come from the server as text.
    admin: [
        'accounts',
        'admin_ai',
        'admin_areas',
        'admin_brand',
        'admin_cms',
        'admin_common',
        'admin_nav',
        'admin_roles',
        'admin_rules',
        'admin_settings',
        'admin_staff',
        'admin_videos',
        'auth',
        'auth_errors',
        'booking',
        'booking_doctor_out',
        'booking_find',
        'booking_office',
        'call_office',
        'common',
        'complaints_desk',
        'contact_desk',
        'content',
        'data',
        'doctors',
        'doctors_admin',
        'doctors_common',
        'feedback',
        'fees',
        'forms',
        'message_texts',
        'money_office',
        'nav',
        'notices',
        'papers',
        'partner_desk',
        'partners',
        'roster',
        'roster_swaps',
        // WP-17: the contents of medicines, and a prescription read by the office.
        'rx_contents',
        'rx_office',
        'rx_page',
        'schedule',
        'site_videos',
        'support_office',
        // WP-22: a lab adds a report; what is wrong with a file is said as to a patient.
        'vault_pages',
        'videos_common',
    ],
};

export function surfaceLoads(surface: WordSurface, wordFile: string): boolean {
    return surface === 'all' || WORDS_OF[surface].includes(wordFile);
}
