// The workspace of one consult (plan-WP-19 decisions 4 and 5, FR-DPT-03): call, patient, notes and prescription on one page, on a phone one
// at a time. All four stand in the page all the while: going from one to the other never ends the call and never loses a word. The page
// is the frame alone; each part asks the server for itself. HEALTH DATA: the title of the tab is one fixed word.
import { Head, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { LeaveGuard } from '@/kit/booking/leave-guard';
import { DoctorCallPart } from '@/kit/call/doctor-part';
import type { DoctorCallNews } from '@/kit/call/doctor-part';
import { Badge } from '@/kit/display/badge';
import { EmergencyLead } from '@/kit/duty/emergency-lead';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { RxWork } from '@/kit/rx/writing';
import { cn } from '@/lib/utils';
import type { WorkPage } from '@/types/work-pages';
import { HistoryPart } from './parts/history';
import { NotesPart } from './parts/notes';
import { RxProposals } from './parts/ai-part';
import { useAi } from './parts/use-ai';
import { ReferPart } from './parts/refer';
import { PrescriptionShelf } from './parts/shelf';

type Part = 'call' | 'patient' | 'notes' | 'prescription';

/** Without `call`: the call goes on where it is, and its own store knows its state. */
const REST = ['consult', 'writing', 'notes'];

export default function Workspace({ consult, call, writing, notes }: WorkPage) {
    const { t } = useI18n();
    // The call of the opening stays, also when a later answer has none (closed): its store lives as long as the page.
    const [firstCall] = useState(call);
    const [part, setPart] = useState<Part>(
        firstCall === null ? 'prescription' : 'call',
    );
    const [news, setNews] = useState<DoctorCallNews | null>(null);
    const saveNotes = useRef<() => Promise<boolean>>(() =>
        Promise.resolve(true),
    );
    const status = news?.status ?? consult.status;
    const known = useRef(consult.status);

    // The two have begun to talk, or the call is over: now there is something to write, or something to close.
    useEffect(() => {
        if (status !== known.current) {
            known.current = status;
            router.reload({ only: REST });
        }
    }, [status]);

    const again = useCallback(
        (done: () => void) =>
            router.reload({
                only: REST,
                onSuccess: done,
            }),
        [],
    );
    const askPatient = useCallback(
        () => router.reload({ only: ['writing'] }),
        [],
    );
    const askConsult = useCallback(
        () => router.reload({ only: ['consult'] }),
        [],
    );
    const askNotes = useCallback(() => router.reload({ only: ['notes'] }), []);
    const onSaver = useCallback((save: () => Promise<boolean>) => {
        saveNotes.current = save;
    }, []);
    const closing = useMemo(
        () => ({
            hint: t('work_page.closing.hint'),
            before: () => saveNotes.current(),
            failed: t('work_page.closing.failed'),
        }),
        [t],
    );

    const { patient, urls } = consult;
    const ai = useAi(urls.ai, status);
    // This login has no right to the consult any more: nothing of the patient stays.
    const isShut = news?.isShut === true;
    const isWaiting = writing === null;
    const parts: Part[] = isShut
        ? ['call']
        : [
              ...(firstCall === null ? [] : (['call'] as const)),
              'patient',
              'notes',
              'prescription',
          ];
    /** On a wide screen every part is there; on a phone the chosen one. */
    const place = (one: Part) =>
        cn(
            'flex min-w-0 flex-col gap-6',
            !isShut && part !== one && 'max-lg:hidden',
        );

    return (
        <AuthWorkArea
            surface="console"
            title={t('work_page.title')}
            activeKey="bookings"
        >
            <Head title={t('work_page.title')} />
            <LeaveGuard
                words={{
                    title: t('rx_page.leave.title'),
                    stay: t('rx_page.leave.stay'),
                    go: t('rx_page.leave.go'),
                    lost: () => t('rx_page.leave.lost'),
                }}
            >
                <div className="mx-auto flex w-full max-w-[1400px] min-w-0 flex-col gap-6">
                    {isShut ? null : (
                        <header className="flex flex-col gap-2">
                            {/* A load of its own, never a visit: the rules of this page about camera and line go with it. */}
                            <a
                                href={urls.back}
                                className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                            >
                                <Icon icon={ArrowLeft} size="sm" />
                                {t('rx_page.back')}
                            </a>
                            <h2 className="text-h2 wrap-anywhere text-text-primary">
                                {patient.name ?? t('call.role.patient')}
                            </h2>
                            <p className="text-body text-text-primary">
                                {[
                                    patient.age === null
                                        ? null
                                        : t('rx_page.words.age', {
                                              n: patient.age,
                                          }),
                                    patient.sex === null
                                        ? null
                                        : t(
                                              `booking_office.own.sex.${patient.sex}`,
                                          ),
                                ]
                                    .filter(Boolean)
                                    .join(', ')}
                            </p>
                            <EmergencyLead url={urls.emergency} />
                            <div className="flex flex-wrap gap-2">
                                <Badge tone="neutral">
                                    {t(`booking.mode.${consult.mode}`)}
                                </Badge>
                                <Badge tone="neutral">
                                    {t(`booking.label.${consult.label}`)}
                                </Badge>
                            </div>
                            {urls.incident === null ? null : (
                                <a
                                    href={urls.incident}
                                    className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                                >
                                    {t('work_page.incident')}
                                </a>
                            )}
                        </header>
                    )}
                    {consult.closedForDoctor ? (
                        <Alert
                            tone="info"
                            title={t('work_page.closed_for_you')}
                        />
                    ) : null}
                    {parts.length === 1 ? null : (
                        <nav
                            aria-label={t('work_page.parts')}
                            className="sticky top-16 z-6 flex gap-1 overflow-x-auto border-b border-border-default bg-surface-page max-md:top-22 lg:hidden"
                        >
                            {parts.map((one) => (
                                <button
                                    key={one}
                                    type="button"
                                    aria-pressed={part === one}
                                    aria-controls={`work-${one}`}
                                    onClick={() => setPart(one)}
                                    className="-mb-px inline-flex min-h-touch shrink-0 items-center gap-2 border-b-2 border-transparent px-3 text-label text-text-primary focus-visible:-outline-offset-4 aria-pressed:border-surface-primary aria-pressed:text-text-link"
                                >
                                    {t(`work_page.part.${one}`)}
                                    {one === 'call' && news?.isInside ? (
                                        <span className="rounded-full bg-surface-success-subtle px-2 text-caption text-text-success">
                                            {t('work_page.call_runs')}
                                        </span>
                                    ) : null}
                                </button>
                            ))}
                        </nav>
                    )}
                    <div
                        className={cn(
                            'grid min-w-0 items-start gap-6',
                            !isShut && 'lg:grid-cols-2',
                        )}
                    >
                        <div className="contents lg:flex lg:min-w-0 lg:flex-col lg:gap-6">
                            {firstCall === null ? null : (
                                <section
                                    id="work-call"
                                    aria-label={t('work_page.part.call')}
                                    className={place('call')}
                                >
                                    <DoctorCallPart
                                        page={firstCall}
                                        isInWork
                                        onNow={setNews}
                                    />
                                </section>
                            )}
                            {isShut ? null : (
                                <section
                                    id="work-patient"
                                    aria-label={t('work_page.part.patient')}
                                    className={place('patient')}
                                >
                                    {urls.history === null ? (
                                        <Alert
                                            tone="info"
                                            title={t(
                                                'work_page.patient.no_consent',
                                            )}
                                        />
                                    ) : (
                                        <HistoryPart url={urls.history} />
                                    )}
                                </section>
                            )}
                        </div>
                        {isShut ? null : (
                            <div className="contents lg:flex lg:min-w-0 lg:flex-col lg:gap-6">
                                <section
                                    id="work-notes"
                                    aria-label={t('work_page.part.notes')}
                                    className={place('notes')}
                                >
                                    {notes === null ? (
                                        <Alert
                                            tone="info"
                                            title={t('work_page.not_yet')}
                                        />
                                    ) : (
                                        <NotesPart
                                            notes={notes}
                                            urls={urls}
                                            ai={ai}
                                            reasonMinChars={
                                                consult.reasonMinChars
                                            }
                                            onSaver={onSaver}
                                            onChanged={askNotes}
                                        />
                                    )}
                                </section>
                                <section
                                    id="work-prescription"
                                    aria-label={t(
                                        'work_page.part.prescription',
                                    )}
                                    className={cn(
                                        place('prescription'),
                                        isWaiting && 'lg:hidden',
                                    )}
                                >
                                    {writing === null ? (
                                        <Alert
                                            tone="info"
                                            title={t('work_page.not_yet')}
                                        />
                                    ) : (
                                        <RxWork
                                            page={writing}
                                            onAgain={again}
                                            onPatient={askPatient}
                                            closing={closing}
                                            shelf={(tools) => (
                                                <>
                                                    <RxProposals
                                                        {...tools}
                                                        hook={ai}
                                                    />
                                                    <PrescriptionShelf
                                                        {...tools}
                                                        urls={urls}
                                                    />
                                                </>
                                            )}
                                        />
                                    )}
                                    {consult.referral === null ? null : (
                                        <ReferPart
                                            offer={consult.referral}
                                            onSent={askConsult}
                                        />
                                    )}
                                </section>
                            </div>
                        )}
                    </div>
                </div>
            </LeaveGuard>
        </AuthWorkArea>
    );
}
