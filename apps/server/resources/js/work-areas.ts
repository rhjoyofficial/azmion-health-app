// Where the pages and the words of every area but the website are found (NFR-03). Each area has a list of its own in areas/, because
// the lists grow with every work package, and nobody should carry the pages of the others. A visitor of the website loads none of
// this: app.tsx and kit/i18n/messages.ts ask for this file (lib/other-areas.ts) when a page of another area is on its way. The
// server names it and the list of the area in the head of such a page (Core\Ui\EarlyFiles), so there both come together with
// the scripts and not after them.
import type { ComponentType } from 'react';
import type { Messages } from '@/kit/i18n/i18n';
import { wordSurfaceOf } from '@/kit/i18n/area-of-page';
import type { WordSurface } from '@/kit/i18n/surfaces';
import type { Locale } from '@/types/ui-kit';

export { surfaceLoads } from '@/kit/i18n/surfaces';

export type PageModule = { default: ComponentType };

const LISTS = {
    patient: () => import('./areas/patient'),
    console: () => import('./areas/console'),
    admin: () => import('./areas/admin'),
    dev: () => import('./areas/dev'),
};

type Area = keyof typeof LISTS;

/** The pages about money of a patient (`patient_money`) stand in the list of the patient, and so on. */
const areaOf = (surface: WordSurface): Area => {
    const [area = ''] = surface.split('_');

    return area in LISTS ? (area as Area) : 'dev';
};

/** What loads the page with this Inertia name ("admin/home"); undefined when its area has no such page. */
export async function workPage(
    name: string,
): Promise<(() => Promise<PageModule>) | undefined> {
    const { pages } = await LISTS[areaOf(wordSurfaceOf(name))]();

    return pages[`../pages/${name}.tsx`];
}

/** The words of an area that the website does not have. Which files a page loads says kit/i18n/surfaces.ts. */
export async function loadWorkMessages(
    locale: Locale,
    surface: WordSurface,
): Promise<Messages> {
    const { loadWords } = await LISTS[areaOf(surface)]();

    return loadWords(locale, surface);
}

const AREA_OF_ADDRESS: Record<string, Area> = {
    app: 'patient',
    console: 'console',
    admin: 'admin',
};

/** The list of the area an address leads to, before the server has said which page it is. Any other address: with the page. */
export async function loadListOfAddress(path: string): Promise<void> {
    const area = AREA_OF_ADDRESS[path.split('/')[1] ?? ''];

    if (area !== undefined) {
        await LISTS[area]();
    }
}
