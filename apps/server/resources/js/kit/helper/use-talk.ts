// One talk with the helper on the page (plan-WP-21, PA-75): what stands there, what is being sent, and the question for the answer that
// still comes. One press has one key: "send again" sends the same key, so it stays one line.
import { useCallback, useEffect, useRef, useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import type { HelperLine, HelperSent, HelperTalk } from '@/types/helper-pages';

const EVERY_MS = 5_000;
/** The question of the clock is no use of the login. */
const POLL = { 'X-Dorodi-Poll': '1' };

export type Press =
    | { text: string }
    | { topic: string }
    | { medicine: string }
    | { value: string };

type Failed = { press: Press; key: string; message: string | null };

export function useTalk({
    first,
    personId,
    talksUrl,
}: {
    first: HelperTalk | null;
    personId: string;
    talksUrl: string;
}) {
    const [talk, setTalk] = useState(first);
    const [older, setOlder] = useState<HelperLine[]>([]);
    const [hasOlder, setHasOlder] = useState(first?.hasMore ?? false);
    const [isDanger, setIsDanger] = useState(first?.level === 'danger');
    const [isBusy, setIsBusy] = useState(false);
    const [failed, setFailed] = useState<Failed | null>(null);
    /** An answer to an older question never replaces a newer one. */
    const turn = useRef(0);

    const show = useCallback((next: HelperTalk) => {
        setTalk((old) => {
            if (old?.id !== next.id) {
                setOlder([]);
                setHasOlder(next.hasMore);
            }

            return next;
        });

        if (next.level === 'danger') {
            setIsDanger(true);
        }
    }, []);

    const id = talk?.id ?? null;
    const refresh = useCallback(async () => {
        if (id === null) {
            return;
        }
        const mine = turn.current;
        const answer = await requestJson<HelperTalk>(`${talksUrl}/${id}`, {
            method: 'GET',
            headers: POLL,
        });

        if (answer.ok && mine === turn.current) {
            show(answer.data);
        }
    }, [id, show, talksUrl]);

    const isWaiting = talk?.isWaiting === true;
    useEffect(() => {
        if (!isWaiting) {
            return;
        }
        const clock = window.setInterval(() => void refresh(), EVERY_MS);

        return () => window.clearInterval(clock);
    }, [isWaiting, refresh]);

    /** True: the line stands in the talk, or it warned. */
    const send = async (press: Press, key: string = crypto.randomUUID()) => {
        if (isBusy) {
            return false;
        }
        turn.current += 1;
        setIsBusy(true);
        setFailed(null);
        const no = (message: string | null) => {
            setIsBusy(false);
            setFailed({ press, key, message });

            return false;
        };
        let to = id;

        if (to === null) {
            const opened = await requestJson<HelperTalk>(talksUrl, {
                body: { person: personId },
            });

            if (!opened.ok) {
                return no(opened.message);
            }
            to = opened.data.id;
            show(opened.data);
        }
        const answer = await requestJson<HelperSent>(
            `${talksUrl}/${to}/messages`,
            { body: { clientKey: key, ...press } },
        );

        if (!answer.ok) {
            return no(answer.message);
        }
        setIsBusy(false);

        if (answer.data.isDanger) {
            setIsDanger(true);
        }

        if (answer.data.talk !== null) {
            show(answer.data.talk);
        }

        return true;
    };

    const end = async (isNotMeant: boolean) => {
        if (id === null) {
            setIsDanger(false);

            return true;
        }
        turn.current += 1;
        setIsBusy(true);
        const answer = await requestJson<null>(`${talksUrl}/${id}/end`, {
            body: { isNotMeant },
        });
        setIsBusy(false);

        if (!answer.ok) {
            return false;
        }
        setTalk(null);
        setOlder([]);
        setHasOlder(false);
        setIsDanger(false);
        setFailed(null);

        return true;
    };

    const lines = [...older, ...(talk?.lines ?? [])];

    const readOlder = async () => {
        const [oldest] = lines;

        if (id === null || oldest === undefined) {
            return;
        }
        const answer = await requestJson<HelperTalk>(
            `${talksUrl}/${id}?before=${oldest.id}`,
            { method: 'GET' },
        );

        if (answer.ok) {
            setOlder((now) => [...answer.data.lines, ...now]);
            setHasOlder(answer.data.hasMore);
        }
    };

    return {
        talk,
        lines,
        hasOlder,
        isDanger,
        isBusy,
        isWaiting,
        failed,
        send,
        end,
        refresh,
        readOlder,
    };
}
