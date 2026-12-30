// The call of the doctor (plan-WP-16, group C): come in, start, tick the three points, end, and say whether it was enough.
import { Suspense, lazy } from 'react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { CallChat } from '@/kit/call/chat';
import { Checklist } from '@/kit/call/checklist';
import { secondsBetween, useServerNow } from '@/kit/call/clock';
import { ConsentTalk, TakeConsentBack } from '@/kit/call/consent-talk';
import { DeviceCheck } from '@/kit/call/devices';
import {
    CallAgainButton,
    EndButton,
    EnoughQuestion,
    RingLine,
    StartButton,
} from '@/kit/call/doctor-bar';
import { Ended, Held, Shut } from '@/kit/call/ended';
import { CallHead } from '@/kit/call/head';
import { useCallNews } from '@/kit/call/news';
import { CallPapers } from '@/kit/call/papers';
import { PeopleStrip } from '@/kit/call/people-strip';
import { ProblemLine } from '@/kit/call/problem';
import { RecordingLine } from '@/kit/call/recording-line';
import { useCallRoom } from '@/kit/call/room';
import { Stage } from '@/kit/call/stage';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import type { CallPage } from '@/types/calls-pages';

const LiveCall = lazy(() => import('@/kit/call/live'));

export default function DoctorCall(page: CallPage) {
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
    const title = t('call.title');

    if (view.isShut) {
        return (
            <AuthWorkArea surface="console" title={title} activeKey="schedule">
                <Shut back={page.urls.back} />
            </AuthWorkArea>
        );
    }

    return (
        <AuthWorkArea surface="console" title={title} activeKey="schedule">
            <div className="mx-auto flex w-full max-w-5xl min-w-0 flex-col gap-6">
                <CallHead page={page} title={title} isInside={isInside} />
                <Suspense fallback={null}>
                    <LiveCall channel={page.channel} onNews={onNews} />
                </Suspense>
                <ProblemLine view={view} room={room} />
                {state.isOver ? (
                    <Ended
                        state={state}
                        prescription={page.urls.prescription}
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
                                        <DateText
                                            value={opensAt}
                                            mode="datetime"
                                        />
                                    </>
                                ) : (
                                    t(`call.waits_doctor.${state.waitsFor}`)
                                )}
                            </p>
                        )}
                        <div className="grid min-w-0 gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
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
                <div className="grid min-w-0 items-start gap-6 lg:grid-cols-2">
                    <CallChat url={page.urls.messages} news={chatNews} />
                    <CallPapers url={page.urls.papers} news={paperNews} />
                </div>
            </div>
        </AuthWorkArea>
    );
}
