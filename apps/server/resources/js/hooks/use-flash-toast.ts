import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from '@/kit/feedback/toast';
import type { FlashToast } from '@/types/ui';

/**
 * Shows a server flash (`Inertia::flash('toast', [...])`) through the kit toast. The message is
 * already translated on the server. Info and warning use the neutral toast (Figma has three tones).
 */
export function useFlashToast(): void {
    useEffect(() => {
        return router.on('flash', (event) => {
            const flash = (event as CustomEvent).detail?.flash;
            const data = flash?.toast as FlashToast | undefined;

            if (!data) {
                return;
            }

            if (data.type === 'success') {
                toast.success(data.message);
            } else if (data.type === 'error') {
                toast.error(data.message);
            } else {
                toast.show(data.message);
            }
        });
    }, []);
}
