import { waitFor } from '@testing-library/react';
import { expect } from 'vite-plus/test';

/**
 * The last line of a test of app.tsx itself, with the real Inertia and a visit. A visit that takes longer than a quarter
 * of a second gets Inertia's progress bar, and that bar fades out on timers after the page is there. A test that ends
 * before the bar is gone leaves them behind, and they run when its window is gone: "document is not defined".
 */
export async function progressBarIsGone(): Promise<void> {
    await waitFor(
        () => expect(document.getElementById('nprogress')).toBeNull(),
        { timeout: 20_000 },
    );
}
