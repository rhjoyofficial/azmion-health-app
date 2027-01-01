// The call of a patient (plan-WP-16, group B): the patient, a manager of the family, a caregiver, or somebody who came with a code. One
// page from ten minutes before the start to the end. It asks for no visit while the call runs: a visit would take the room with it.
import { router } from '@inertiajs/react';
import { Suspense, lazy, useEffect, useRef } from 'react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { CallChat } from '@/kit/call/chat';
import { secondsBetween, useServerNow } from '@/kit/call/clock';
import { ConsentTalk, TakeConsentBack } from '@/kit/call/consent-talk';
import { DeviceCheck } from '@/kit/call/devices';
import { Ended, Held, Shut } from '@/kit/call/ended';
import { CallHead } from '@/kit/call/head';
import { CallInvite } from '@/kit/call/invite';
import { NetworkBar } from '@/kit/call/network-bar';
import { useCallNews } from '@/kit/call/news';
import { CallPapers } from '@/kit/call/papers';
import { PeopleStrip } from '@/kit/call/people-strip';
import { ProblemLine } from '@/kit/call/problem';
import { RecordingLine } from '@/kit/call/recording-line';
import { Ring } from '@/kit/call/ring';
import { useCallRoom } from '@/kit/call/room';
import { Stage } from '@/kit/call/stage';
import { DateText } from '@/kit/display/text';
import { useI18n } from '@/kit/i18n/i18n';
import type { CallPage } from '@/types/calls-pages';

const LiveCall = lazy(() => import('@/kit/call/live'));

export default function PatientCall(page: CallPage) {
    const { t } = useI18n();
    const { view, room } = useCallRoom(page);
    const { state, phase } = view;
    const now = useServerNow(state.now);
    const { opensAt } = page.consult;
    const isOpen = opensAt !== null && secondsBetween(now, opensAt) === 0;
    const isInside = phase === 'inside' || phase === 'coming_back';
    const isPaused = state.status === 'interrupted' && state.room === null;
    const { onNews, chatNews, paperNews } = useCallNews(room);
    const title = t('call.title');

    // "A doctor now" may get another doctor before the call begins: the name at the top is then asked for again, and nothing else.
    const shownDoctor = useRef(page.state.doctorId);
    useEffect(() => {
        if (state.doctorId !== null && state.doctorId !== shownDoctor.current) {
            shownDoctor.current = state.doctorId;
            router.reload({ only: ['doctor'] });
        }
    }, [state.doctorId]);

    if (view.isShut) {
        return (
            <AuthWorkArea
                surface="patient_web"
                title={title}
                activeKey="bookings"
                actingFor={null}
            >
                <Shut back={page.urls.back} />
            </AuthWorkArea>
        );
    }

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="bookings"
            actingFor={null}
        >
            <div className="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
                <CallHead page={page} title={title} isInside={isInside} />
                <Suspense fallback={null}>
                    <LiveCall channel={page.channel} onNews={onNews} />
                </Suspense>
                {state.isOver ? (
                    <Ended state={state} />
                ) : (
                    <>
                        <ProblemLine view={view} room={room} />
                        {state.ring?.isRinging === true &&
                        !isInside &&
                        page.isPatientSide &&
                        page.urls.ringAnswer !== null ? (
                            <Ring
                                doctor={page.doctor}
                                isBusy={phase === 'entering'}
                                onAccept={() => void room.answerBell()}
                                onDecline={() => void room.declineBell()}
                            />
                        ) : null}
                        <Held state={state} isDoctor={false} />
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
                                    t(`call.waits.${state.waitsFor}`)
                                )}
                            </p>
                        )}
                        {isInside ? (
                            <>
                                <Stage page={page} view={view} room={room} />
                                <PeopleStrip state={state} />
                                <TakeConsentBack
                                    page={page}
                                    view={view}
                                    room={room}
                                />
                            </>
                        ) : (
                            <>
                                <NetworkBar
                                    view={view}
                                    room={room}
                                    isVideo={false}
                                />
                                <PeopleStrip state={state} />
                                {isPaused ? (
                                    <p className="text-body text-text-secondary">
                                        {t('call.paused')}
                                    </p>
                                ) : (
                                    <DeviceCheck
                                        page={page}
                                        view={view}
                                        room={room}
                                        mayJoin={isOpen}
                                        joinLabel={t('call.join')}
                                    />
                                )}
                            </>
                        )}
                    </>
                )}
                {/* Before, during and after the call: the server says until when something may still be added. */}
                <div className="grid min-w-0 items-start gap-6">
                    {page.urls.messages === null ? null : (
                        <CallChat url={page.urls.messages} news={chatNews} />
                    )}
                    {page.urls.papers === null ? null : (
                        <CallPapers url={page.urls.papers} news={paperNews} />
                    )}
                    {/* The patient and a manager of the family alone, and nobody is asked into a call that is over. */}
                    {page.urls.invitations === null || state.isOver ? null : (
                        <CallInvite
                            url={page.urls.invitations}
                            news={state.people.length}
                        />
                    )}
                </div>
            </div>
        </AuthWorkArea>
    );
}
