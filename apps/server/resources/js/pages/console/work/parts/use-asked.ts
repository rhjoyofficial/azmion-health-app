// One paper or list that a part asks for when it opens, and asks for again on the word of the doctor. The server writes every opening of
// health data into the access log, so nothing here asks twice by itself. An answer that comes after the part is gone is dropped.
import { useEffect, useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';

export function useAsked<Answer>(url: string) {
    const [answer, setAnswer] = useState<Answer | null>(null);
    const [hasFailed, setFailed] = useState(false);
    const [isBusy, setBusy] = useState(true);
    const [round, setRound] = useState(1);

    useEffect(() => {
        let isGone = false;

        void requestJson<Answer>(url, { method: 'GET' }).then((got) => {
            if (isGone) {
                return;
            }

            setBusy(false);
            setFailed(!got.ok);

            if (got.ok) {
                setAnswer(got.data);
            } else if (got.status === 404 || got.status === 403) {
                // It is hidden or gone now: nothing of it stays.
                setAnswer(null);
            }
        });

        return () => {
            isGone = true;
        };
    }, [url, round]);

    const again = () => {
        setBusy(true);
        setRound((before) => before + 1);
    };

    return { answer, hasFailed, isBusy, again };
}
