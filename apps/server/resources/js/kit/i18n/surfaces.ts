// Which word files a page loads (plan-WP-10, lead decision K5): the files of its area only, so a patient on
// a phone does not download the words of the staff. surfaces.test.ts reads the source of every page: a page
// that uses a word of a file its area does not load fails there, and the message names the line to add here.
// No page of the website loads this file: work-areas.ts brings it. The area of a page stands in area-of-page.ts.
import siteWords from './site-words.json';

export { wordSurfaceOf } from './area-of-page';

export type WordSurface =
    | 'site'
    | 'patient'
    | 'patient_home'
    | 'patient_money'
    | 'patient_call'
    | 'patient_now'
    | 'patient_videos'
    | 'patient_orders'
    | 'patient_review'
    | 'patient_assist'
    | 'patient_helper'
    | 'console'
    | 'console_call'
    | 'console_work'
    | 'admin'
    | 'admin_help'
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
        // WP-16b.
        'recording',
        // WP-17: the prescriptions of a person.
        'rx_my',
        'rx_report',
        'support',
        'vault_pages',
        // Measured values and their marks.
        'vault_values',
    ],
    // The first page after the sign-in, the one that is opened most: only what it shows itself.
    patient_home: [
        'accounts',
        'auth',
        'booking_find',
        'common',
        'data',
        'feedback',
        'forms',
        'home',
        'nav',
        'notices',
    ],
    // The pages about money. In the list of a patient, their words would make every page of a patient heavier.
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
    // The health videos: the player and the cards have the words of the website.
    patient_videos: [
        'accounts',
        'auth',
        'common',
        'data',
        'feedback',
        'nav',
        'notices',
        'site_videos',
        'videos',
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
        // Where the money is that goes back, in the words of the page of the payment.
        'payments',
        'services',
    ],
    // "How was it?", opened from a notice: few words, and no other page carries them.
    patient_helper: [
        'accounts',
        'auth',
        'auth_errors',
        'booking_find',
        'common',
        'data',
        'feedback',
        'forms',
        'helper_page',
        'nav',
        'notices',
    ],
    // Who helps the patient now, opened from a notice.
    patient_assist: [
        'accounts',
        'assist',
        'auth',
        'auth_errors',
        'booking_steps',
        'common',
        'data',
        'feedback',
        'forms',
        'nav',
        'notices',
    ],
    patient_review: [
        'accounts',
        'auth',
        'auth_errors',
        'common',
        'data',
        'feedback',
        'forms',
        'nav',
        'notices',
        'reviews',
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
    // The workspace of a consult (WP-19): the call, the record of the patient, the notes and the prescription.
    console_work: [
        'accounts',
        'admin_common',
        // The lines of the menu, as on every page of the console.
        'admin_nav',
        // What the AI proposes after the call (WP-20).
        'ai',
        'auth',
        // Signing asks for the PIN again.
        'auth_errors',
        'booking',
        'booking_office',
        'call',
        'common',
        'console_vault',
        'data',
        'doctors',
        'duty_desk',
        'feedback',
        'fees',
        'forms',
        'nav',
        'notices',
        'roster',
        // The warnings that only the doctor of the prescription may read (WP-17).
        'rx_office',
        'rx_page',
        'vault_pages',
        'work_emergency',
        'work_page',
        'work_shelf',
    ],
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
        // The home page: the day of the doctor (WP-19).
        'console_day',
        'console_vault',
        'console_videos',
        // WP-19: requests about signed papers.
        'corrections',
        'data',
        'doctors',
        'duty_desk',
        'earnings',
        'feedback',
        'fees',
        'forms',
        // WP-19: "something went wrong".
        'incident',
        'incident_desk',
        'nav',
        'notices',
        'questions',
        // WP-16b.
        'recording',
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
        'vault_values',
        'work_chats',
        // The way to the question of an emergency access stands on the desk, on a danger value and on a chat.
        'work_emergency',
        'work_numbers',
        'work_office',
        'work_shelf',
    ],
    // Staff. The names of settings and permissions come from the server as text.
    admin: [
        'accounts',
        // The medical lead reads the drafts of a consult (WP-20).
        'ai',
        'admin_ai',
        'admin_areas',
        'admin_audit',
        'admin_brand',
        'admin_cms',
        'admin_common',
        'admin_deletions',
        'admin_fraud',
        'admin_nav',
        'admin_roles',
        'admin_rules',
        'admin_settings',
        'admin_staff',
        'admin_system',
        'admin_videos',
        'video_reports',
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
        // The medical lead reads a form with a reason (WP-19).
        'duty_desk',
        'incident',
        'incident_desk',
        'nav',
        'notices',
        'office_orders',
        'papers',
        // WP-16b.
        'recording',
        'recording_office',
        'partner_desk',
        'partners',
        'perks_admin',
        'reports',
        'reviews_desk',
        'roster',
        'roster_swaps',
        // WP-17: the contents of medicines, and a prescription read by the office.
        'rx_contents',
        'rx_office',
        'rx_page',
        'schedule',
        'site_videos',
        'staff_home',
        'support_office',
        // WP-22: a lab adds a report; what is wrong with a file is said as to a patient.
        'vault_pages',
        'videos_common',
        // The numbers of a doctor (WP-19).
        'work_numbers',
    ],
    // A health worker beside a patient (WP-24): the pages of a booking, of paying and of the call in the frame of the staff.
    admin_help: [
        'accounts',
        'admin_common',
        'admin_nav',
        'assist',
        'auth',
        'auth_errors',
        'booking',
        'booking_find',
        'booking_mine',
        'booking_steps',
        'call',
        'common',
        'data',
        'feedback',
        'forms',
        'nav',
        'notices',
        'payments',
        'referrals',
        'vault_pages',
    ],
};

/** The word files in the list of an area (areas/): what one of its pages loads and the website does not have. */
export function wordFilesOfArea(area: string): string[] {
    const files = Object.entries(WORDS_OF)
        .filter(([surface]) => surface.split('_')[0] === area)
        .flatMap(([, names]) => names);

    return [...new Set(files)]
        .filter((name) => !siteWords.includes(name))
        .sort();
}

export function surfaceLoads(surface: WordSurface, wordFile: string): boolean {
    return surface === 'all' || WORDS_OF[surface].includes(wordFile);
}
