// The area of a page. Part of the first script of every page, so nothing stands here that grows with an area: the lists of the word
// files are in surfaces.ts, which comes with work-areas.ts and never to a visitor of the website (site/site-start.test.ts).
import type { WordSurface } from './surfaces';

/** Pages whose folder does not say their area. */
const AREA_OF_PAGE: Record<string, WordSurface> = {
    // Opened from a text message: the frame of the website, the words of an account.
    'website/freeze': 'patient',
    'website/number-move-object': 'patient',
    // The notice centre: one page, a file for each website.
    'shared/notices/patient': 'patient',
    'shared/notices/console': 'console',
    'shared/notices/admin': 'admin',
    // The support page of a login: the same for patients and doctors.
    'shared/support/patient': 'patient',
    'shared/support/console': 'console',
    // Its complaints, the same way.
    'shared/complaints/patient-list': 'patient',
    'shared/complaints/patient-one': 'patient',
    'shared/complaints/console-list': 'console',
    'shared/complaints/console-one': 'console',
    // The error page of every area; two word files, and the shortest list holds both.
    error: 'site',
};

const AREA_OF_FOLDER: Record<string, WordSurface> = {
    'patient/home': 'patient_home',
    'patient/instant': 'patient_now',
    'patient/payments': 'patient_money',
    'patient/calls': 'patient_call',
    'patient/videos': 'patient_videos',
    'patient/services': 'patient_orders',
    'patient/orders': 'patient_orders',
    'patient/reviews': 'patient_review',
    'patient/assist': 'patient_assist',
    'patient/helper': 'patient_helper',
    'patient/doctor-chats': 'patient_helper',
    'console/calls': 'console_call',
    // The record in an emergency is the part "patient" of the workspace.
    'console/emergency': 'console_work',
    'console/work': 'console_work',
    // The health worker beside a patient: the booking, the payment and the call of the patient in the frame of the staff.
    'admin/hw': 'admin_help',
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
