// Whether what is on the screen is still shared (plan-WP-18 decisions 14 and 42). Only the server
// knows, so these pages ask it again: before the picture links end, when the doctor comes back to
// the page, and when something could not be opened. 404 = the share is over, 403 = this doctor may
// not read records any more; the page then takes everything of the patient off the screen.
// Every question carries `X-Dorodi-Poll`: the page asks, not the doctor, so it is no activity and a
// paper left open never keeps somebody signed in (IdleTimeout).
import { router } from '@inertiajs/react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { useOtherPageAtTop } from '@/lib/open-at-top';
import { countFromNow } from '@/lib/time-gone';

const POLL = 'X-Dorodi-Poll';

/** Back in the tab sooner than this: nothing is asked. */
const AWAY_MS = 60_000;

/** How often an open paper looks at its clock. After a failed question it is also the next try. */
const LOOK_MS = 15_000;

export type Refusal = 'ended' | 'forbidden';

/** One question at a time: the page asks for one of its own props again. */
export function useShareCheck() {
    const openAtTop = useOtherPageAtTop();
    const asking = useRef(false);
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);
    const [refusal, setRefusal] = useState<Refusal | null>(null);

    /**
     * `unsure` = no yes and no no: the server gave no answer, or one that says nothing. Gives false when another
     * question is still on its way and this one was not asked.
     */
    const ask = (prop: string, unsure?: () => void): boolean => {
        if (asking.current) {
            return false;
        }

        asking.current = true;
        setBusy(true);
        router.reload({
            only: [prop],
            headers: { [POLL]: '1' },
            onSuccess: (page) => {
                setFailed(false);
                openAtTop(page);
            },
            onHttpException: ({ status }) => {
                if (status === 404 || status === 403) {
                    setRefusal(status === 404 ? 'ended' : 'forbidden');
                } else {
                    setFailed(true);
                    unsure?.();
                }

                return false;
            },
            onNetworkError: () => {
                setFailed(true);
                unsure?.();

                return false;
            },
            onFinish: () => {
                asking.current = false;
                setBusy(false);
            },
        });

        return true;
    };

    return { ask, busy, failed, refusal };
}

/**
 * A link of this page led to a 404. The page stays and says what that means, instead of the general
 * "we could not find this page".
 */
export function useDeadLink(found: () => void): void {
    const tell = useEffectEvent(found);

    useEffect(
        () =>
            router.on('httpException', ({ detail }) => {
                if (detail.response.status !== 404) {
                    return;
                }

                tell();

                return false;
            }),
        [],
    );
}

/** The check of a list page. `lost` = a row could not be opened, and the list was asked again. */
export function useListCheck(
    /** The prop with the rows. */
    rows: 'people' | 'items',
    /**
     * A small prop that is refused with the rows. It tells why "Load more" got nothing and leaves
     * the rows alone. The list of patients has none: it is never refused.
     */
    proof?: 'personName',
) {
    const { ask, refusal } = useShareCheck();
    const [lost, setLost] = useState(false);
    const away = useRef<(() => number) | null>(null);

    useDeadLink(() => {
        setLost(true);
        ask(rows);
    });

    const again = useEffectEvent(() => ask(rows));
    const moreFailed = useEffectEvent(() => {
        if (proof) {
            ask(proof);
        }
    });

    useEffect(() => {
        const looked = () => {
            if (document.hidden) {
                away.current = countFromNow();
            } else if (away.current !== null && away.current() >= AWAY_MS) {
                away.current = null;
                again();
            }
        };
        document.addEventListener('visibilitychange', looked);

        // The history brings the old rows back without asking anybody.
        const stopNavigate = router.on('navigate', ({ detail }) => {
            if (detail.type === 'history') {
                again();
            }
        });

        // The list keeps the reason of a failure to itself (kit/data/use-list.ts), so the page
        // sees it here: a visit for the rows that finished without a success.
        let worked: string | undefined;
        const stopSuccess = router.on('success', ({ detail }) => {
            worked = detail.visitId;
        });
        const stopFinish = router.on('finish', ({ detail: { visit } }) => {
            if (
                visit.completed &&
                visit.only.includes(rows) &&
                !(POLL in visit.headers) &&
                visit.id !== worked
            ) {
                moreFailed();
            }
        });

        return () => {
            document.removeEventListener('visibilitychange', looked);
            stopNavigate();
            stopSuccess();
            stopFinish();
        };
    }, [rows]);

    return { refusal, lost };
}

/**
 * The check of an open paper: it asks for `pages` one minute before their links end, counted from
 * their arrival, and only while somebody can see the tab. At the known end of the share it asks once
 * more, in every tab: a later end keeps the paper, a no or no answer takes it away.
 */
export function useFreshPages(
    pages: unknown,
    linkMinutes: number,
    secondsLeft: number,
) {
    const check = useShareCheck();
    const age = useRef<() => number>(() => 0);
    const [over, setOver] = useState(false);

    const atTheEnd = useEffectEvent(() =>
        check.ask('pages', () => setOver(true)),
    );
    useEffect(() => {
        const gone = countFromNow();
        let timer: ReturnType<typeof setTimeout>;
        const wait = () => {
            const left = secondsLeft * 1000 - gone();

            if (left > 0) {
                // A timer can stand still while the device sleeps: it looks at the clocks again soon after the end of that.
                timer = setTimeout(wait, Math.min(left, LOOK_MS));
            } else if (!atTheEnd()) {
                timer = setTimeout(wait, 1_000);
            }
        };
        wait();

        return () => clearTimeout(timer);
        // New pages are a new answer, and its seconds count from there.
    }, [secondsLeft, pages]);

    useEffect(() => {
        age.current = countFromNow();
    }, [pages]);

    const look = useEffectEvent(() => {
        const life = Math.max(linkMinutes - 1, 0.5) * 60_000;
        // Looked at every time, also in a hidden tab: the count is made of many small steps.
        const isOld = age.current() >= life;

        if (!document.hidden && check.refusal === null && isOld) {
            check.ask('pages');
        }
    });

    // The history brings an old paper back without asking anybody.
    const cameBack = useEffectEvent(() => check.ask('pages'));

    useEffect(() => {
        const clock = window.setInterval(() => look(), LOOK_MS);
        const now = () => look();
        document.addEventListener('visibilitychange', now);
        const stopNavigate = router.on('navigate', ({ detail }) => {
            if (detail.type === 'history') {
                cameBack();
            }
        });

        return () => {
            stopNavigate();
            window.clearInterval(clock);
            document.removeEventListener('visibilitychange', now);
        };
    }, []);

    return { ...check, refusal: over ? 'ended' : check.refusal } as const;
}
