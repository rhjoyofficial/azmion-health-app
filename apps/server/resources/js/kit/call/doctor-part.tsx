// The call of the doctor (plan-WP-16, group C): come in, start, tick the three points, end, and say whether it was enough. It stands on
// its own page and as one part of the workspace of a consult (plan-WP-19 decision 4).
import { Suspense, lazy, useEffect } from 'react';
import { CallChat } from './chat';
import { Checklist } from './checklist';
import { secondsBetween, useServerNow } from './clock';
import { ConsentTalk, TakeConsentBack } from './consent-talk';
import { DeviceCheck } from './devices';
import {
    CallAgainButton,
    EndButton,
    EnoughQuestion,
    RingLine,
    StartButton,
} from './doctor-bar';
import { Ended, Held, Shut } from './ended';
import { CallHead } from './head';
import { useCallNews } from './news';
import { CallPapers } from './papers';
import { PeopleStrip } from './people-strip';
import { ProblemLine } from './problem';
import { RecordingLine } from './recording-line';
import { useCallRoom } from './room';
import { Stage } from './stage';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { CallPage } from '@/types/calls-pages';

const LiveCall = lazy(() => import('@/kit/call/live'));

/** What the page around the call has to know of it. */
export type DoctorCallNews = {
    status: CallPage['state']['status'];
    isInside: boolean;
    /** This login has no right to the consult any more: nothing of the patient may stay on the page. */
    isShut: boolean;
};

export function DoctorCallPart({
    page,
    isInWork = false,
    onNow,
}: {
    page: CallPage;
    /** Inside the workspace: the page has a head of its own and the prescription stands beside it. */
    isInWork?: boolean;
    onNow?: (news: DoctorCallNews) => void;
}) {
    const { t } = useI18n();
    const { view, room } = useCallRoom(page);
    const { state, phase } = view;
    const now = useServerNow(state.now);
    const { opensAt } = page.consult;
    const isOpen = opensAt !== null && secondsBetween(now, opensAt) === 0;
    const isInside = phase === 'inside' || phase === 'coming_back';
    const isPaused = state.status === 'interrupted' && state.room === null;
    const isStarted = state.room !== null && state.room.startedAt !== null;
    const { onNews, chatNews, paperNews } = useCallNews(room);
    const { status } = state;
    const { isShut } = view;

    useEffect(
        () => onNow?.({ status, isInside, isShut }),
        [onNow, status, isInside, isShut],
    );

    if (isShut) {
        return <Shut back={page.urls.back} />;
    }

    return (
        <div className="mx-auto flex w-full max-w-5xl min-w-0 flex-col gap-6">
            {isInWork ? null : (
                <CallHead
                    page={page}
                    title={t('call.title')}
                    isInside={isInside}
                />
            )}
            <Suspense fallback={null}>
                <LiveCall channel={page.channel} onNews={onNews} />
            </Suspense>
            <ProblemLine view={view} room={room} />
            {state.isOver ? (
                <Ended
                    state={state}
                    prescription={isInWork ? null : page.urls.prescription}
                />
            ) : null}
            <EnoughQuestion page={page} view={view} room={room} />
            {state.isOver ? null : (
                <>
                    <Held state={state} isDoctor />
                    {state.doctor?.adultMissing === true ? (
                        <Alert
                            tone="warning"
                            announce
                            title={t('call.doctor.adult_missing')}
                        />
                    ) : null}
                    <RecordingLine page={page} view={view} room={room} />
                    <ConsentTalk page={page} view={view} room={room} />
                    {state.waitsFor === null ||
                    state.consentTalk !== null ||
                    isPaused ? null : (
                        <p
                            role="status"
                            className="text-body-strong text-text-primary"
                        >
                            {opensAt !== null && !isOpen ? (
                                <>
                                    {t('call.opens_at')}{' '}
                                    <DateText value={opensAt} mode="datetime" />
                                </>
                            ) : (
                                t(`call.waits_doctor.${state.waitsFor}`)
                            )}
                        </p>
                    )}
                    <div
                        className={cn(
                            'grid min-w-0 gap-6',
                            !isInWork && 'lg:grid-cols-[minmax(0,1fr)_20rem]',
                        )}
                    >
                        <div className="flex min-w-0 flex-col gap-4">
                            {isInside ? (
                                <Stage
                                    page={page}
                                    view={view}
                                    room={room}
                                    ending={
                                        <EndButton
                                            page={page}
                                            view={view}
                                            room={room}
                                        />
                                    }
                                />
                            ) : isPaused ? null : (
                                <>
                                    <DeviceCheck
                                        page={page}
                                        view={view}
                                        room={room}
                                        mayJoin={isOpen}
                                        joinLabel={t('call.join')}
                                    />
                                    {/* Out of the room the doctor can still end what runs. */}
                                    {isStarted ? (
                                        <EndButton
                                            page={page}
                                            view={view}
                                            room={room}
                                        />
                                    ) : null}
                                </>
                            )}
                            {isPaused &&
                            state.doctor?.canCallAgain === true &&
                            state.doctor.question === null ? (
                                <CallAgainButton
                                    page={page}
                                    view={view}
                                    room={room}
                                />
                            ) : null}
                        </div>
                        <div className="flex min-w-0 flex-col gap-4">
                            {isInside ? (
                                <StartButton
                                    page={page}
                                    view={view}
                                    room={room}
                                />
                            ) : null}
                            <RingLine page={page} view={view} room={room} />
                            <PeopleStrip state={state} />
                            <Checklist
                                points={state.doctor?.checklist ?? []}
                                isBusy={view.isBusy}
                                onTick={(key, to) =>
                                    void room.act(page.urls.checklist, {
                                        method: 'PUT',
                                        body: { key, state: to },
                                    })
                                }
                            />
                            <TakeConsentBack
                                page={page}
                                view={view}
                                room={room}
                            />
                        </div>
                    </div>
                </>
            )}
            {/* Before, during and after the call: the server says until when something may still be added. */}
            <div
                className={cn(
                    'grid min-w-0 items-start gap-6',
                    !isInWork && 'lg:grid-cols-2',
                )}
            >
                {page.urls.messages === null ? null : (
                    <CallChat url={page.urls.messages} news={chatNews} />
                )}
                {page.urls.papers === null ? null : (
                    <CallPapers url={page.urls.papers} news={paperNews} />
                )}
            </div>
        </div>
    );
}
