// The proposals of the AI for the workspace (plan-WP-20, routes of 20b). The page asks for them apart from everything else, looks again
// while something is being written, and stays silent when the server does not answer: the workspace is whole without them.
import { useCallback, useEffect, useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import { useOnce } from '@/kit/rx/use-once';
import type { WorkAi, WorkAiItem, WorkAiKind } from '@/types/work-pages';

export const LOOK_AGAIN_MS = 15_000;

const isUnderWay = (ai: WorkAi) =>
    ai.state === 'hearing' ||
    (ai.state === 'ready' &&
        Object.values(ai.drafts).some((draft) => draft.state === 'writing'));

export function useAi(url: string | null, status: string) {
    const [ai, setAi] = useState<WorkAi | null>(null);
    /** The words of a refusal; empty: the server did not answer. */
    const [problem, setProblem] = useState<string | null>(null);
    const [round, setRound] = useState(0);
    const look = useCallback(() => setRound((before) => before + 1), []);

    useEffect(() => {
        if (url === null) {
            return;
        }

        let isGone = false;
        void requestJson<WorkAi>(url, { method: 'GET' }).then((got) => {
            if (isGone) {
                return;
            }

            if (got.ok) {
                setAi(got.data);
            } else if ([401, 403, 404].includes(got.status)) {
                // Closed to this doctor now: nothing of it stays.
                setAi(null);
            }
        });

        return () => {
            isGone = true;
        };
    }, [url, status, round]);

    useEffect(() => {
        if (ai === null || !isUnderWay(ai)) {
            return;
        }

        const timer = window.setTimeout(look, LOOK_AGAIN_MS);

        return () => window.clearTimeout(timer);
    }, [ai, look, round]);

    const { run, busy: isBusy } = useOnce();

    const send = async (address: string, body: Record<string, unknown>) => {
        setProblem(null);
        const got = await run<Partial<WorkAiItem>>(address, body);

        if (got === null || got.is === 'done') {
            return got;
        }

        setProblem(got.is === 'refused' ? (got.failure.message ?? '') : '');
        look();

        return null;
    };

    /** True when the server has it. */
    const decide = async (
        item: WorkAiItem,
        decision: WorkAiItem['decision'],
    ): Promise<boolean> => {
        const got = await send(`${url}/items/${item.id}/decision`, {
            decision,
            version: item.version,
        });

        if (got === null) {
            return false;
        }

        setAi((now) =>
            now === null
                ? null
                : {
                      ...now,
                      drafts: mapItems(now.drafts, (one) =>
                          one.id === item.id ? { ...one, ...got.data } : one,
                      ),
                  },
        );

        return true;
    };

    const again = async (kind: WorkAiKind) => {
        if ((await send(`${url}/drafts/${kind}/again`, {})) !== null) {
            look();
        }
    };

    return { ai, isBusy, problem, decide, again };
}

export type AiHook = ReturnType<typeof useAi>;

function mapItems(
    drafts: WorkAi['drafts'],
    change: (item: WorkAiItem) => WorkAiItem,
): WorkAi['drafts'] {
    const mapped = { ...drafts };

    for (const kind of Object.keys(drafts) as WorkAiKind[]) {
        mapped[kind] = {
            ...drafts[kind],
            items: drafts[kind].items.map(change),
        };
    }

    return mapped;
}
