// The room of a call for a page: `useCallRoom(page)`. The page draws `view` and calls what it needs; everything else is in room-store.ts.
import { useEffect, useState, useSyncExternalStore } from 'react';
import type { CallPage } from '@/types/calls-pages';
import { CallRoomStore } from './room-store';
import type { CallView } from './room-store';

export function useCallRoom(page: CallPage): {
    view: CallView;
    room: CallRoomStore;
} {
    const [room] = useState(() => new CallRoomStore(page, page.state));
    const view = useSyncExternalStore(
        room.subscribe,
        room.snapshot,
        room.snapshot,
    );

    useEffect(() => room.start(), [room]);
    useStaysAwake(view.phase === 'inside');

    return { view, room };
}

/** The screen stays on while somebody talks, where the browser can do that. It lets go by itself when the page is hidden. */
function useStaysAwake(isIn: boolean): void {
    useEffect(() => {
        if (!isIn || !('wakeLock' in navigator)) {
            return;
        }
        let lock: WakeLockSentinel | null = null;
        let isOver = false;
        const hold = () => {
            if (document.hidden) {
                return;
            }
            navigator.wakeLock.request('screen').then(
                (held) => {
                    if (isOver) {
                        void held.release();
                    } else {
                        lock = held;
                    }
                },
                () => {
                    // A phone that saves its battery says no: the call goes on.
                },
            );
        };
        hold();
        document.addEventListener('visibilitychange', hold);

        return () => {
            isOver = true;
            document.removeEventListener('visibilitychange', hold);
            void lock?.release();
        };
    }, [isIn]);
}
