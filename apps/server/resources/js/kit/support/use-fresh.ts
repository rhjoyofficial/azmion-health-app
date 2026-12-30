// Some props of the open page, asked again while somebody can see it. The page asks, not the person: it is no activity and keeps nobody
// signed in (IdleTimeout). Whatever fails, the page stays as it is and the next turn asks again.
import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef } from 'react';

export function useFresh(only: string[], everyMs: number): () => void {
    const props = useRef(only);
    const isAsking = useRef(false);

    const refresh = useCallback(() => {
        if (document.hidden || isAsking.current) {
            return;
        }

        isAsking.current = true;
        router.reload({
            only: props.current,
            headers: { 'X-Dorodi-Poll': '1' },
            onHttpException: () => false,
            onNetworkError: () => false,
            onFinish: () => {
                isAsking.current = false;
            },
        });
    }, []);

    useEffect(() => {
        const clock = window.setInterval(refresh, everyMs);
        document.addEventListener('visibilitychange', refresh);

        return () => {
            window.clearInterval(clock);
            document.removeEventListener('visibilitychange', refresh);
        };
    }, [refresh, everyMs]);

    return refresh;
}
