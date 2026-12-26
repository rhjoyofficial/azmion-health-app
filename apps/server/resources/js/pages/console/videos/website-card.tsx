// The yes or no of the doctor to the public website (plan-WP-23 decision 17), a switch that acts at once. Only this card writes it, and
// it goes to the server beside the other writes of the page, so neither of them ends the other.
import { router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import type { JsonResult } from '@/kit/admin/request-json';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Spinner } from '@/kit/feedback/spinner';
import { Switch } from '@/kit/forms/switch';
import { useI18n } from '@/kit/i18n/i18n';
import { SignedOutNote } from '@/kit/media/signed-out';
import { VideoCard } from '@/kit/media/video-parts';
import type { MyVideoPageProps } from '@/types/console-videos';

type Problem =
    | { kind: 'signed-out' | 'lost' }
    | { kind: 'refused'; words: string | null };

/**
 * The last press counts. One request at a time, so the server gets the presses in their order; a press while one is on its way waits
 * for it, and only the last of them is sent.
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

    // The page was loaded again and says something new.
    if (fromPage !== isAllowed) {
        setFromPage(isAllowed);
        setKnown(isAllowed);
    }

    const press = async (next: boolean) => {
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
        } else if (result.status === 401 || result.status === 419) {
            setProblem({ kind: 'signed-out' });

            return;
        } else if (result.status === 0) {
            setProblem({ kind: 'lost' });
        } else {
            setProblem({ kind: 'refused', words: result.message });
        }

        router.reload({
            only: ['website'],
            onSuccess: ({ props }) => {
                const { website } = props as unknown as MyVideoPageProps;

                // No answer came, but the press did arrive.
                if (!result.ok && website.isAllowed === asked) {
                    setProblem(null);
                    setSaved(true);
                }
            },
            // Without a line the card already says what is known.
            onNetworkError: () => false,
        });
    };

    return {
        shown: pressed ?? known,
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
                    tone="danger"
                    announce
                    title={t(
                        problem.kind === 'lost'
                            ? 'videos_common.form.no_answer'
                            : 'console_videos.website_failed',
                    )}
                >
                    {problem.kind === 'refused' ? problem.words : null}
                </Alert>
            )}
            <Switch
                label={t('console_videos.website_switch')}
                hint={t(
                    website.isPublicNow
                        ? 'console_videos.website_now'
                        : 'console_videos.website_not_now',
                )}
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
