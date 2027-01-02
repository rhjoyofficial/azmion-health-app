import type {
    Auth,
    SessionTimeout,
    SharedAuthProblem,
    SharedDutyAlerts,
    SharedMenuCounts,
    SharedNotices,
    SharedPickedPerson,
    SharedStepUp,
    SharedUnreadNotices,
} from '@/types/auth';
import type { BrandProp, SidebarState, UiPrefs } from '@/types/ui-kit';

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        // Exactly the keys of App\Core\Ui\SharedUiProps::share() plus Inertia's own (plan-WP-06
        // R2): no index signature, so a page reading a prop the server does not share fails tsc.
        sharedPageProps: {
            auth: Auth;
            brand: BrandProp;
            prefs: UiPrefs;
            sampleMode: boolean;
            sessionTimeout: SessionTimeout;
            sidebar: SidebarState;
            notices: SharedNotices;
            stepUp: SharedStepUp;
            problem: SharedAuthProblem;
            pickedPerson: SharedPickedPerson;
            menuCounts?: SharedMenuCounts;
            dutyAlerts?: SharedDutyAlerts | null;
            unreadNotices?: SharedUnreadNotices;
            /** "A doctor now" is sold (App\Modules\Booking\Http\Support\DoctorNowMenu): only on the pages of a signed-in patient. */
            doctorNow?: true;
        };
    }
}
