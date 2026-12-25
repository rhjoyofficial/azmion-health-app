// A refusal that outlives its form (browser walk M3). An answer from an old tab comes back with a page on which that offer is no
// longer open, so the buttons, their dialog and the words in it are gone. The page keeps the words and shows them itself.
import { useState } from 'react';
import type { RunAction } from '@/kit/auth/step-up-dialog';

/**
 * Wraps the `run` of a page about one offer. `words` is null while the offer that was asked about is still the open one: then
 * the dialog or the sheet is still there and says it.
 */
export function useKeptRefusal(
    run: RunAction,
    openId: string | null,
): { run: RunAction; words: string | null } {
    const [refused, setRefused] = useState<{
        words: string;
        openId: string | null;
    } | null>(null);

    const keeping: RunAction = (action, options = {}) => {
        setRefused(null);
        run(action, {
            ...options,
            onError: (errors) => {
                const words = errors.form;

                if (typeof words === 'string') {
                    setRefused({ words, openId });
                }

                options.onError?.(errors);
            },
        });
    };

    return {
        run: keeping,
        words:
            refused !== null && refused.openId !== openId
                ? refused.words
                : null,
    };
}
