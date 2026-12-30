// What the live line says goes where it belongs: the room asks how the call stands, the chat and the papers ask for what is new.
import { useCallback, useState } from 'react';
import type { CallRoomStore } from './room-store';

/** What the events of the channel are about. */
export type CallNews = 'state' | 'messages' | 'papers';

export function useCallNews(room: CallRoomStore): {
    onNews: (what: CallNews) => void;
    chatNews: number;
    paperNews: number;
} {
    const [chatNews, setChatNews] = useState(0);
    const [paperNews, setPaperNews] = useState(0);
    const onNews = useCallback(
        (what: CallNews) => {
            if (what === 'state') {
                void room.ask();
            } else if (what === 'messages') {
                setChatNews((news) => news + 1);
            } else {
                setPaperNews((news) => news + 1);
            }
        },
        [room],
    );

    return { onNews, chatNews, paperNews };
}
