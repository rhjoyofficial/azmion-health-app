import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { sayAsToast } from '@/kit/feedback/toast';
import { flashWords } from './server-words';

/** Shows a server flash (`Inertia::flash('toast', [...])`) through the kit toast. */
export function useFlashToast(): void {
    useEffect(() => {
        return router.on('flash', (event) => {
            const words = flashWords(event);

            if (words) {
                sayAsToast(words);
            }
        });
    }, []);
}
