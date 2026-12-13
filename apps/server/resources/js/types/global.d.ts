import type { Auth } from '@/types/auth';
import type { BrandProp, SidebarState, UiPrefs } from '@/types/ui-kit';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        // Exactly the keys of App\Core\Ui\SharedUiProps::share() plus Inertia's own (plan-WP-06
        // R2): no index signature, so a page reading a prop the server does not share fails tsc.
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            brand: BrandProp;
            prefs: UiPrefs;
            sampleMode: boolean;
            sidebar: SidebarState;
        };
    }
}
