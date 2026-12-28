// Which word files a page loads (plan-WP-10, lead decision K5): the files of its area only, so a patient on
// a phone does not download the words of the staff. surfaces.test.ts reads the source of every page: a page
// that uses a word of a file its area does not load fails there, and the message names the line to add here.
import siteWords from './site-words.json';

export type WordSurface =
    | 'site'
    | 'patient'
    | 'patient_money'
    | 'console'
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
        'booking_steps',
        'common',
        'data',
        'feedback',
        'forms',
        'nav',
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
        'payments',
        'vault_pages',
    ],
    // Doctors.
    console: [
        'accounts',
        'admin_common',
        'admin_nav',
        'auth',
        'auth_errors',
        'booking',
        'booking_office',
        'common',
        'console_vault',
        'console_videos',
        'data',
        'doctors',
        'feedback',
        'fees',
        'forms',
        'nav',
        'roster',
        'roster_swaps',
        'schedule',
        // The player of a video.
        'site_videos',
        'videos_common',
    ],
    // Staff. The names of settings and permissions come from the server as text.
    admin: [
        'accounts',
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
        'booking_office',
        'common',
        'content',
        'data',
        'doctors',
        'doctors_admin',
        'doctors_common',
        'feedback',
        'fees',
        'forms',
        'money_office',
        'nav',
        'papers',
        'roster',
        'roster_swaps',
        'schedule',
        'site_videos',
        'videos_common',
    ],
};

/** Pages whose folder does not say their area. */
const AREA_OF_PAGE: Record<string, WordSurface> = {
    // Opened from a text message: the frame of the website, the words of an account.
    'website/freeze': 'patient',
    'website/number-move-object': 'patient',
    // The error page of every area; two word files, and the shortest list holds both.
    error: 'site',
};

const AREA_OF_FOLDER: Record<string, WordSurface> = {
    'patient/payments': 'patient_money',
    website: 'site',
    patient: 'patient',
    console: 'console',
    admin: 'admin',
};

/** The area of a page component, by its Inertia name ("website/home"); any other page loads every file. */
export function wordSurfaceOf(page: string): WordSurface {
    const [area = '', part = ''] = page.split('/');

    return (
        AREA_OF_PAGE[page] ??
        AREA_OF_FOLDER[`${area}/${part}`] ??
        AREA_OF_FOLDER[area] ??
        'all'
    );
}

export function surfaceLoads(surface: WordSurface, wordFile: string): boolean {
    return surface === 'all' || WORDS_OF[surface].includes(wordFile);
}
