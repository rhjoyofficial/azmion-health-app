import { waitFor } from '@testing-library/react';
import { expect } from 'vite-plus/test';

/**
 * The last line of a test of app.tsx itself, with the real Inertia, that ends on a page of a work area. The app stays
 * mounted, and what it still does comes into a window that is gone. Two things come late: Inertia's progress bar, which
 * fades out on timers after a visit of more than a quarter of a second ("document is not defined"), and the region of the
 * toasts, which is loaded after the page ("window is not defined").
 */
export async function appIsAtRest(): Promise<void> {
    await waitFor(
        () => {
            expect(document.getElementById('nprogress')).toBeNull();
            expect(
                document.querySelector('section[aria-live="polite"]'),
            ).not.toBeNull();
        },
        { timeout: 20_000 },
    );
}
