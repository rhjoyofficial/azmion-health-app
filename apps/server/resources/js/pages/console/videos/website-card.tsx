// The yes or no of the doctor to the public website (plan-WP-23 decision 17), a switch that acts at once. Only this card writes it, and
// it goes to the server beside the other writes of the page, so neither of them ends the other.
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import type { JsonFailure, JsonResult } from '@/kit/admin/request-json';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Spinner } from '@/kit/feedback/spinner';
import { Switch } from '@/kit/forms/switch';
import { useI18n } from '@/kit/i18n/i18n';
import { rest } from '@/kit/media/rest';
import { SignedOutNote } from '@/kit/media/signed-out';
import { VideoCard } from '@/kit/media/video-parts';
import { workWithoutVisit } from '@/lib/page-activity';
import type { MyVideoPageProps } from '@/types/console-videos';

type Problem =
    | { kind: 'signed-out' }
    /** No answer came, or the server had a problem: nobody knows whether the press arrived. */
    | { kind: 'unsure'; pressed: boolean }
    | { kind: 'refused'; words: string | null };

const LONGEST_PAUSE_MS = 30_000;

/** The words of our server, never those of the machine ("Server Error"). */
const wordsOf = ({ code, message }: JsonFailure) =>
    code === null ? null : message;

const isSignedOut = ({ status }: JsonFailure) =>
    status === 401 || status === 419;

/** An answer that says nothing about the press. */
const isNoAnswer = ({ status }: JsonFailure) =>
    status === 0 || status === 429 || status >= 500;

/** The card shows the website as it is now. Without a line it already says what is known. */
const loadWebsite = () =>
    router.reload({ only: ['website'], onNetworkError: () => false });

/**
 * The last press counts. One request at a time, so the server gets the presses in their order; a press while one is on its way waits
 * for it, and only the last of them is sent. A press whose answer never came is no answer: the page asks what counts until it knows.
 */
function useLastPress(url: string, isAllowed: boolean) {
    /** What the server has, as far as this page knows. */
    const [known, setKnown] = useState(isAllowed);
    const [fromPage, setFromPage] = useState(isAllowed);
    const [pressed, setPressed] = useState<boolean | null>(null);
    const [problem, setProblem] = useState<Problem | null>(null);
    const [isSaved, setSaved] = useState(false);
    const last = useRef(isAllowed);
    const isRunning = useRef(false);
    const asking = useRef<AbortController | null>(null);
    useEffect(() => () => asking.current?.abort(), []);

    // The page was loaded again and says something new.
    if (fromPage !== isAllowed) {
        setFromPage(isAllowed);
        setKnown(isAllowed);
    }

    /** Soon, then more and more seldom, and at once when the browser says that the line is back. */
    const askWhatCounts = async (asked: boolean) => {
        const controller = new AbortController();
        const { signal } = controller;
        asking.current = controller;

        for (let tries = 1; ; tries += 1) {
            try {
                await rest(
                    Math.min(1000 * 2 ** tries, LONGEST_PAUSE_MS),
                    signal,
                    true,
                );
            } catch {
                return;
            }
            const result = await requestJson<{ allowed: boolean }>(url, {
                method: 'GET',
                // An open page alone keeps nobody signed in.
                headers: workWithoutVisit().headers,
                signal,
            });

            // Pressed again, or the page is left.
            if (signal.aborted) {
                return;
            }

            if (result.ok) {
                const isArrived = result.data.allowed === asked;
                setKnown(result.data.allowed);
                setSaved(isArrived);
                setProblem(isArrived ? null : { kind: 'refused', words: null });
                loadWebsite();

                return;
            }

            if (isSignedOut(result)) {
                setProblem({ kind: 'signed-out' });

                return;
            }

            if (!isNoAnswer(result)) {
                setProblem({ kind: 'refused', words: wordsOf(result) });

                return;
            }
        }
    };

    const press = async (next: boolean) => {
        asking.current?.abort();
        last.current = next;
        setPressed(next);
        setProblem(null);
        setSaved(false);

        if (isRunning.current) {
            return;
        }
        isRunning.current = true;
        let asked: boolean;
        let result: JsonResult<null>;

        do {
            asked = last.current;
            result = await requestJson<null>(url, {
                method: 'PUT',
                body: { allowed: asked },
            });
        } while (asked !== last.current);

        isRunning.current = false;
        setPressed(null);

        if (result.ok) {
            setKnown(asked);
            setSaved(true);
        } else if (isSignedOut(result)) {
            setProblem({ kind: 'signed-out' });

            return;
        } else if (isNoAnswer(result)) {
            setProblem({ kind: 'unsure', pressed: asked });
            void askWhatCounts(asked);

            return;
        } else {
            setProblem({ kind: 'refused', words: wordsOf(result) });
        }

        loadWebsite();
    };

    return {
        shown:
            pressed ?? (problem?.kind === 'unsure' ? problem.pressed : known),
        isWaiting: pressed !== null,
        isSaved,
        problem,
        press,
    };
}

export function WebsiteCard({
    website,
    url,
}: {
    website: MyVideoPageProps['website'];
    url: string;
}) {
    const { t } = useI18n();
    const { shown, isWaiting, isSaved, problem, press } = useLastPress(
        url,
        website.isAllowed,
    );
    const [isAsking, setAsking] = useState(false);

    return (
        <VideoCard
            title={t('console_videos.website')}
            description={t('console_videos.website_text')}
        >
            {problem === null ? null : problem.kind === 'signed-out' ? (
                <SignedOutNote />
            ) : (
                <Alert
                    tone={problem.kind === 'unsure' ? 'warning' : 'danger'}
                    announce
                    title={t(
                        problem.kind === 'unsure'
                            ? 'console_videos.website_unsure'
                            : 'console_videos.website_failed',
                    )}
                >
                    {problem.kind === 'refused' ? problem.words : null}
                </Alert>
            )}
            <Switch
                label={t('console_videos.website_switch')}
                hint={
                    problem?.kind === 'unsure'
                        ? undefined
                        : t(
                              website.isPublicNow
                                  ? 'console_videos.website_now'
                                  : 'console_videos.website_not_now',
                          )
                }
                checked={shown}
                onCheckedChange={(isAllowed) => {
                    if (!isAllowed && website.isPublicNow) {
                        setAsking(true);
                    } else {
                        void press(isAllowed);
                    }
                }}
            />
            <p
                role="status"
                className="flex items-center gap-2 text-small text-text-secondary empty:hidden"
            >
                {isWaiting ? (
                    <>
                        <Spinner size="sm" decorative />
                        <span>{t('console_videos.website_saving')}</span>
                    </>
                ) : isSaved ? (
                    t('videos_common.form.saved')
                ) : null}
            </p>
            {shown && website.needsCaptions ? (
                <Alert
                    tone="info"
                    title={t('console_videos.website_captions')}
                />
            ) : null}
            <ConfirmDialog
                open={isAsking}
                onOpenChange={setAsking}
                title={t('console_videos.website_off.title')}
                description={t('console_videos.website_off.text')}
                confirmLabel={t('console_videos.website_off.confirm')}
                onConfirm={() => {
                    setAsking(false);
                    void press(false);
                }}
            />
        </VideoCard>
    );
}
