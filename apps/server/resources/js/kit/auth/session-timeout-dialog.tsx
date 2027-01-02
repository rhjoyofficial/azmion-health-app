// AD-02 / DC-32 session timeout (plan-WP-07 decision 27, R28) and the signed-in frame of the WP-07
// pages that carries it. The server ends an idle session after the admin's minutes; the dialog
// warns 120 seconds before. A navigation or a form POST counts as activity; so does typing and choosing,
// which the page tells the server at the keepalive URL, once a minute at most, and so does the button
// "Stay signed in". When the time is up it says so and asks the server, which ends the session with that
// question, or says how long it still runs because another tab was used. Where something may be unsaved
// the page stays: the sign-in opens in a new tab, and coming back here is enough to go on. The same window
// comes when a save meets the end of the login (419, a login ended elsewhere). The frame also shows the
// one-time "set up your authenticator again" banner after a recovery-code sign-in.
import { http, router, usePage } from '@inertiajs/react';
import type { PendingVisit } from '@inertiajs/core';
import {
    BadgeCheck,
    Banknote,
    BellRing,
    CalendarDays,
    CalendarClock,
    ChartColumn,
    CircleHelp,
    Clapperboard,
    ClipboardList,
    ClipboardX,
    FilePen,
    FileText,
    FlaskConical,
    FolderHeart,
    House,
    MessageCircle,
    MessageSquareWarning,
    MessagesSquare,
    Pill,
    ShieldAlert,
    ShieldCheck,
    Sparkles,
    Star,
    TriangleAlert,
    Stethoscope,
    TimerReset,
    UserRound,
    Wallet,
    Zap,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { useBesidePatient } from '@/kit/auth/beside-patient';
import { usePickedPerson } from '@/kit/accounts/acting-for-bar';
import { Button, buttonVariants } from '@/kit/actions/button';
import { Dialog } from '@/kit/feedback/dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { adminNav } from '@/kit/navigation/admin-nav';
import type { NavNode } from '@/kit/navigation/nav-tree';
import {
    AdminLayout,
    ConsoleLayout,
    PatientWebLayout,
} from '@/kit/layouts/work-area-layouts';
import { requestJson } from '@/kit/admin/request-json';
import { forgetAtTheEnd, signInPageOf } from '@/lib/forget-history';
import {
    ACTIVITY_EVENT,
    SIGNED_OUT_EVENT,
    hasUnsaved,
    keepsItself,
    onFieldWork,
    openedAnew,
    signInAddress,
} from '@/lib/page-activity';
import { createSessionTimer } from '@/lib/session-timer';
import type { SessionTimer, SessionTimerPhase } from '@/lib/session-timer';
import type { SharedPickedPerson } from '@/types/auth';
import type { AuthSurface, SessionTimeoutProps } from '@/types/auth-pages';
import { RecoveryCodeBanner } from './recovery-code-banner';

const ASK_MS = 15_000;
/** Typing is told to the server once in this time at most. */
const TELL_MS = 60_000;
/** The keepalive names the person of this page, and somebody else is signed in in this browser now (SessionController). */
const OF_ANOTHER = 409;
/** App\Modules\Foundation\Support\LostStep::NOTICE: the write was not done. */
const STEP_LOST = 'signed_out_unsaved';

/** The person goes to another page, or opens this one anew: its words end with that visit whatever comes, so the sign-in page may. */
const isLeaving = ({
    method,
    url,
    async,
    prefetch,
    preserveState,
}: PendingVisit) =>
    method === 'get' &&
    !async &&
    !prefetch &&
    (url.pathname !== window.location.pathname || preserveState !== true);

/**
 * How long the server keeps the session of this person; 0 = it is over. The question is no activity (`X-Dorodi-Poll`), and a
 * session whose time is up ends with it: the answer is then the sign-in page. No answer counts as the end too.
 */
async function secondsLeftThere(url: string, user: string | null) {
    const result = await requestJson<{ secondsLeft?: number } | null>(url, {
        body: { user },
        headers: { 'X-Dorodi-Poll': '1' },
        signal: AbortSignal.timeout(ASK_MS),
    });

    return result.ok ? (result.data?.secondsLeft ?? 0) : 0;
}

export function SessionTimeoutDialog({
    idleMinutes,
    warnBeforeSeconds,
    keepaliveUrl,
    signOutUrl,
    children,
}: SessionTimeoutProps & {
    /** Stands in the window before the end and after it: 999 on a page whose own 999 it covers. */
    children?: ReactNode;
}) {
    const { t } = useI18n();
    const [phase, setPhase] = useState<SessionTimerPhase>('idle');
    const [left, setLeft] = useState<number>(warnBeforeSeconds);
    /** Set at the end, when something of this page may be nowhere else: the page stays, and this says why. */
    const [kept, setKept] = useState<'kept' | 'step_lost' | null>(null);
    const [isNotYet, setNotYet] = useState(false);
    const timer = useRef<SessionTimer | null>(null);
    const lookAgain = useRef<() => Promise<boolean>>(async () => false);
    const endOfThisPage = useRef(() => {});
    const shared = usePage().props as unknown as SharedSignedIn;
    const user = shared.auth?.user?.id ?? null;

    // The window comes and goes with its page.
    useEffect(openedAnew, []);

    useEffect(() => {
        let isGone = false;
        const askServer = async () => {
            const seconds = await secondsLeftThere(keepaliveUrl, user);

            if (isGone || seconds <= 0) {
                return false;
            }

            heardAt = Date.now();
            clock.start(seconds);
            setKept(null);
            setPhase(clock.phase());

            return true;
        };
        const over = (why: 'kept' | 'step_lost') => {
            clock.end();
            setNotYet(false);
            setKept(hasUnsaved() ? why : null);
            setPhase('expired');
            window.dispatchEvent(new Event(SIGNED_OUT_EVENT));
        };
        // The other person goes on; only this page is over, and its pages of before are not theirs.
        const ofAnother = () => {
            forgetAtTheEnd();
            over('kept');
        };
        lookAgain.current = askServer;
        endOfThisPage.current = ofAnother;
        const clock = createSessionTimer({
            idleMinutes,
            warnBeforeSeconds,
            onWarn: (seconds) => {
                setLeft(seconds);
                setPhase('warning');
            },
            onTick: setLeft,
            onExpire: () => {
                setNotYet(false);
                setKept(hasUnsaved() ? 'kept' : null);
                setPhase('expired');
                forgetAtTheEnd();
                void askServer().then((runs) => {
                    if (!runs && !isGone) {
                        window.dispatchEvent(new Event(SIGNED_OUT_EVENT));
                    }
                });
            },
        });
        /** The server heard of somebody at this page, or was told so in vain. */
        let heardAt = Date.now();
        let isTelling = false;
        timer.current = clock;
        clock.start();

        // R28: every page visit (a navigation or a form POST) is activity; prefetches are not.
        const active = () => {
            heardAt = Date.now();
            clock.reset();
            setPhase(clock.phase());
        };
        // Work without a visit says so itself (page-activity.ts), and only what the server counted too.
        window.addEventListener(ACTIVITY_EVENT, active);

        const tell = async () => {
            if (
                isTelling ||
                clock.phase() === 'expired' ||
                Date.now() - heardAt < TELL_MS
            ) {
                return;
            }

            isTelling = true;
            const answer = await requestJson(keepaliveUrl, {
                body: { user },
                signal: AbortSignal.timeout(ASK_MS),
            });
            isTelling = false;

            if (isGone || clock.phase() === 'expired') {
                return;
            }

            if (answer.ok) {
                active();
            } else if ([401, 419].includes(answer.status)) {
                over('kept');
            } else if (answer.status === OF_ANOTHER) {
                ofAnother();
            } else {
                // Not counted here either. The next letter after a minute says it again.
                heardAt = Date.now();
            }
        };
        // Coming back from the tab of the sign-in: only then the server says that the session of this person runs.
        const cameBack = () => {
            if (
                clock.phase() === 'expired' &&
                document.visibilityState === 'visible'
            ) {
                void askServer();
            }
        };
        window.addEventListener('focus', cameBack);
        document.addEventListener('visibilitychange', cameBack);

        // The answer that would put the sign-in page in place of this one, read before Inertia shows it.
        const visits = new Map<string, PendingVisit>();
        const unwatch = http.onResponse((response) => {
            const page = signInPageOf(response);

            if (page === null || !hasUnsaved() || keepsItself()) {
                return response;
            }

            const all = [...visits.values()];
            const isStepLost = page.props?.notice === STEP_LOST;
            const isWrite = all.some(({ method }) => method !== 'get');

            // A write that was done and ended the login itself (signing out, a deleted application) goes its way.
            if (isWrite ? isStepLost : !all.some(isLeaving)) {
                router.cancelAll({ prefetch: false });
                over(isStepLost ? 'step_lost' : 'kept');
            }

            return response;
        });
        const stops = [
            router.on('navigate', active),
            router.on('start', ({ detail: { visit } }) => {
                visits.set(visit.id, visit);
            }),
            router.on('finish', ({ detail: { visit } }) => {
                visits.delete(visit.id);
            }),
            onFieldWork(() => void tell()),
            unwatch,
        ];

        return () => {
            isGone = true;
            stops.forEach((stop) => stop());
            window.removeEventListener('focus', cameBack);
            document.removeEventListener('visibilitychange', cameBack);
            window.removeEventListener(ACTIVITY_EVENT, active);
            clock.stop();
            timer.current = null;
        };
    }, [idleMinutes, warnBeforeSeconds, keepaliveUrl, user]);

    const stay = () => {
        timer.current?.reset();
        setPhase('idle');
        router.post(
            keepaliveUrl,
            { user },
            {
                preserveScroll: true,
                preserveState: true,
                onHttpException: ({ status }) => {
                    if (status === OF_ANOTHER) {
                        endOfThisPage.current();

                        return false;
                    }
                },
            },
        );
    };

    const signInAgain = () => {
        // The server ended the session: any visit lands on the sign-in page.
        router.visit(`${window.location.pathname}${window.location.search}`);
    };

    const goOn = async () => {
        setNotYet(false);
        setNotYet(!(await lookAgain.current()));
    };

    if (phase === 'expired' && kept !== null) {
        return (
            <Dialog
                open
                onOpenChange={(open) => {
                    // Nothing closes it before the session runs again: the words under it cannot be saved.
                    if (!open) {
                        void goOn();
                    }
                }}
                icon={TimerReset}
                title={t('auth.signed_out')}
                description={t(`auth.session.${kept}`)}
                closeLabel={t('auth.session.go_on')}
            >
                {children ? <div className="mb-3">{children}</div> : null}
                <a
                    href={signInAddress()}
                    target="_blank"
                    rel="noreferrer"
                    className={buttonVariants({
                        variant: 'secondary',
                        block: true,
                    })}
                >
                    {t('auth.sign_in_again')}
                    <span className="sr-only"> ({t('auth.new_tab')})</span>
                </a>
                <p role="status" className="mt-3 text-text-danger empty:hidden">
                    {isNotYet ? t('auth.session.not_yet') : ''}
                </p>
            </Dialog>
        );
    }

    if (phase === 'expired') {
        return (
            <Dialog
                open
                onOpenChange={(open) => {
                    if (!open) {
                        signInAgain();
                    }
                }}
                icon={TimerReset}
                title={t('auth.signed_out')}
                description={t('auth.session.expired_body', { m: idleMinutes })}
                closeLabel={t('auth.sign_in_again')}
            >
                {children}
            </Dialog>
        );
    }

    return (
        <Dialog
            open={phase === 'warning'}
            onOpenChange={(open) => {
                // Closing the warning (Escape, the button) is activity: stay signed in.
                if (!open) {
                    stay();
                }
            }}
            icon={TimerReset}
            title={t('auth.session.title')}
            description={
                left > 60
                    ? t('auth.session_ends', { m: Math.ceil(left / 60) })
                    : t('auth.session_ends_seconds', { s: left })
            }
            closeLabel={t('auth.stay_signed_in')}
        >
            {children ? <div className="mb-3">{children}</div> : null}
            {/* AD-02: an outlined Sign out beside the main Stay signed in. */}
            <Button
                variant="secondary"
                block
                onClick={() => router.post(signOutUrl)}
            >
                {t('auth.sign_out')}
            </Button>
        </Dialog>
    );
}

// The menus of the work pages. Admin: the registry `kit/navigation/admin-nav.ts` (shared base of
// WP-08 and WP-09), where each work package adds its pages. Patient and console: the two-item
// menus of WP-07 until their own WPs bring the real ones (WP-08 added Account to the patient
// menu; WP-19 console).
const menus: Record<AuthSurface, NavNode[]> = {
    patient_web: [
        {
            key: 'home',
            labelKey: 'nav.patient.home',
            icon: House,
            href: '/app',
        },
        // WP-12: the three addresses send on to the person who is picked. This one is there only while it is sold (patientMenu below).
        {
            key: 'now',
            labelKey: 'nav.patient.now',
            icon: Zap,
            href: '/app/instant',
            permission: 'booking.queue.join',
        },
        {
            key: 'book',
            labelKey: 'nav.patient.book',
            icon: Stethoscope,
            href: '/app/book',
        },
        {
            key: 'bookings',
            labelKey: 'nav.patient.consults',
            icon: CalendarDays,
            href: '/app/bookings',
        },
        // WP-22: tests ordered at a partner, of the person who is picked.
        {
            key: 'orders',
            labelKey: 'nav.patient.orders',
            icon: FlaskConical,
            href: '/app/orders',
            permission: 'services.orders.place',
        },
        // WP-13: what this login paid; it stands alone and names no person.
        {
            key: 'payments',
            labelKey: 'nav.patient.payments',
            icon: Wallet,
            href: '/app/payments',
            permission: 'payments.payments.read_own',
        },
        // WP-18: the own records; of the picked person once there is one (patientMenu below).
        {
            key: 'vault',
            labelKey: 'nav.patient.health_records',
            icon: FolderHeart,
            href: '/app/vault',
            permission: 'vault.records.read',
        },
        // WP-17: sends on to the person who is picked, like the consults.
        {
            key: 'prescriptions',
            labelKey: 'nav.patient.prescriptions',
            icon: Pill,
            href: '/app/prescriptions',
            permission: 'prescriptions.prescriptions.read',
        },
        // WP-21: the helper, about the person who is picked.
        {
            key: 'helper',
            labelKey: 'nav.patient.helper',
            icon: Sparkles,
            href: '/app/helper',
            permission: 'ai.helper.use',
        },
        // WP-23b: the health videos, for the login itself.
        {
            key: 'videos',
            labelKey: 'nav.patient.videos',
            icon: Clapperboard,
            href: '/app/videos',
            permission: 'education.videos.watch',
        },
        // WP-08: the Account area (WB-27: profile, family, caregivers, sharing, consents, data rights).
        {
            key: 'account',
            labelKey: 'nav.patient.account',
            icon: UserRound,
            href: '/app/account',
        },
        // WP-15b: writing to us, as the login itself.
        {
            key: 'support',
            labelKey: 'nav.support',
            icon: MessageCircle,
            href: '/app/support',
            permission: 'support.chat.use',
        },
        {
            key: 'complaints',
            labelKey: 'nav.complaints',
            icon: MessageSquareWarning,
            href: '/app/complaints',
            permission: 'support.complaints.file',
        },
        {
            key: 'security',
            labelKey: 'auth.security.title',
            icon: ShieldCheck,
            href: '/app/settings/security',
        },
    ],
    console: [
        {
            key: 'home',
            labelKey: 'nav.console.today',
            icon: House,
            href: '/console',
        },
        // WP-11: the key of the duty roles. The page is a 404 to an applicant and to a doctor without one.
        {
            key: 'shifts',
            labelKey: 'roster.my.title',
            icon: CalendarClock,
            href: '/console/shifts',
            permission: 'doctors.duty_status.set_own',
        },
        // WP-12b: the page a duty doctor works on.
        {
            key: 'duty',
            labelKey: 'duty_desk.menu',
            icon: BellRing,
            href: '/console/duty',
            permission: 'doctors.duty_status.set_own',
        },
        // WP-12: the own booked consults of a doctor.
        {
            key: 'bookings',
            labelKey: 'nav.console.consults',
            icon: Stethoscope,
            href: '/console/bookings',
            permission: 'booking.intake.read',
        },
        // WP-19: the questions of patients that wait for an answer in writing. Who leads a shift gives one to another doctor there.
        {
            key: 'chats',
            labelKey: 'nav.console.inbox',
            icon: MessagesSquare,
            href: '/console/chats',
            permissions: [
                'doctor_portal.chats.answer',
                'doctor_portal.queue.assign',
            ],
        },
        // WP-19: a supervisor ends what a doctor left open.
        {
            key: 'unfinished',
            labelKey: 'nav.console.unfinished',
            icon: ClipboardX,
            href: '/console/office/unfinished',
            permission: 'prescriptions.consults.close_for_doctor',
        },
        // WP-19: what a doctor writes often.
        {
            key: 'templates',
            labelKey: 'nav.console.templates',
            icon: ClipboardList,
            href: '/console/templates',
            permission: 'doctor_portal.templates.manage_own',
        },
        {
            key: 'performance',
            labelKey: 'nav.console.performance',
            icon: ChartColumn,
            href: '/console/performance',
            permission: 'doctor_portal.performance.read',
        },
        // WP-17: reports that patients sent after a consult.
        {
            key: 'reports',
            labelKey: 'nav.console.reports',
            icon: FileText,
            href: '/console/reports',
            permission: 'doctor_portal.chats.answer',
        },
        {
            // No key: an applicant has no role, and the page answers 404 to a login without an application.
            key: 'application',
            labelKey: 'nav.console.application',
            icon: FileText,
            href: '/console/application',
        },
        {
            key: 'schedule',
            labelKey: 'nav.console.schedule',
            icon: CalendarDays,
            href: '/console/schedule',
            permission: 'doctors.schedule.edit_own',
        },
        // WP-16b: what was said about the own calls, without a name.
        {
            key: 'quality',
            labelKey: 'nav.console.quality',
            icon: Star,
            href: '/console/quality',
            permission: 'calls.recordings.watch',
        },
        // WP-19: requests about papers this doctor signed.
        {
            key: 'corrections',
            labelKey: 'nav.console.corrections',
            icon: FilePen,
            href: '/console/corrections',
            permission: 'accounts.data_rights.process',
        },
        // WP-19: "something went wrong", for the medical lead.
        {
            key: 'incident',
            labelKey: 'nav.console.incident',
            icon: TriangleAlert,
            href: '/console/incidents/new',
            permission: 'admin.incidents.report',
        },
        // WP-18: the key the page asks for (plan-WP-18 decision 42); an applicant has none.
        // WP-18b: the doctors on duty; the number of the waiting ones stands beside it.
        {
            key: 'critical-alerts',
            labelKey: 'console_vault.alerts.title',
            icon: BellRing,
            href: '/console/critical-alerts',
            permission: 'vault.critical_alerts.acknowledge',
        },
        {
            key: 'shared-records',
            labelKey: 'console_vault.people.title',
            icon: FolderHeart,
            href: '/console/shared-records',
            permission: 'vault.records.read',
        },
        {
            key: 'credentials',
            labelKey: 'nav.console.credentials',
            icon: BadgeCheck,
            href: '/console/credentials',
            permission: 'doctors.credentials.upload_own',
        },
        {
            key: 'profile',
            labelKey: 'doctors.profile.page_title',
            icon: UserRound,
            href: '/console/profile',
            permission: 'doctors.application.submit_own',
        },
        // WP-23: the health videos of the doctor, also of a paused one.
        {
            key: 'videos',
            labelKey: 'nav.console.videos',
            icon: Clapperboard,
            href: '/console/videos',
            permission: 'education.videos.manage_own',
        },
        {
            // No key, as the application: the offer flow begins before the approval.
            key: 'fee-offers',
            labelKey: 'fees.own.title',
            icon: Banknote,
            href: '/console/fee-offers',
        },
        // WP-13: the own money of a doctor.
        {
            key: 'earnings',
            labelKey: 'nav.console.earnings',
            icon: Wallet,
            href: '/console/earnings',
            permission: 'payments.withdrawals.request',
        },
        {
            key: 'support',
            labelKey: 'nav.support',
            icon: MessageCircle,
            href: '/console/support',
            permission: 'support.chat.use',
        },
        {
            key: 'complaints',
            labelKey: 'nav.complaints',
            icon: MessageSquareWarning,
            href: '/console/complaints',
            permission: 'support.complaints.file',
        },
        // Our questions to the doctor, and for a supervisor the complaints of their shifts.
        {
            key: 'questions',
            labelKey: 'nav.console.questions',
            icon: CircleHelp,
            href: '/console/questions',
            permission: 'support.complaints.answer_own',
        },
        {
            key: 'shift-complaints',
            labelKey: 'nav.console.shift_complaints',
            icon: ClipboardList,
            href: '/console/shift-complaints',
            permission: 'support.complaints.handle',
        },
        // WP-24: the incidents of the shifts of a supervisor.
        {
            key: 'incidents',
            labelKey: 'nav.console.incidents',
            icon: ShieldAlert,
            href: '/console/incidents',
            permission: 'admin.incidents.investigate',
        },
        {
            key: 'security',
            labelKey: 'auth.security.title',
            icon: ShieldCheck,
            href: '/console/settings/security',
        },
    ],
    admin: adminNav,
};

/**
 * "Health records" opens the records of the person picked on the home page, so a paper never lands with
 * somebody else. Without the right there is no entry: it would end on "not found".
 */
function patientMenu(
    picked: SharedPickedPerson,
    isDoctorNowSold: boolean,
): NavNode[] {
    return menus.patient_web.flatMap((item) => {
        if (item.key === 'now' && !isDoctorNowSold) {
            return [];
        }
        if (item.key !== 'vault' || !picked) {
            return [item];
        }

        return picked.mayReadVault
            ? [{ ...item, href: `/app/people/${picked.personId}/vault` }]
            : [];
    });
}

type SharedSignedIn = {
    auth?: { user?: { id?: string; name?: string | null } | null } | null;
    /** The timeout data of a signed-in page (SessionTimeoutProps); absent before sign-in. */
    sessionTimeout?: SessionTimeoutProps | null;
};

/**
 * The signed-in frame of a WP-07 page: the surface's work-area layout (CR-15 sidebar), the menu,
 * the person, and the session timeout dialog when the server shares `sessionTimeout`.
 */
export function AuthWorkArea({
    surface: ownSurface,
    title,
    activeKey,
    actingFor,
    sessionWindow,
    children,
}: {
    surface: AuthSurface;
    title: string;
    activeKey:
        | 'home'
        | 'book'
        | 'bookings'
        | 'orders'
        | 'chats'
        | 'templates'
        | 'performance'
        | 'unfinished'
        | 'payments'
        | 'vault'
        | 'account'
        | 'shifts'
        | 'duty'
        | 'application'
        | 'schedule'
        | 'quality'
        | 'prescriptions'
        | 'helper'
        | 'reports'
        | 'critical-alerts'
        | 'shared-records'
        | 'credentials'
        | 'profile'
        | 'fee-offers'
        | 'earnings'
        | 'videos'
        | 'notices'
        | 'support'
        | 'complaints'
        | 'questions'
        | 'corrections'
        | 'incident'
        | 'incidents'
        | 'shift-complaints'
        | 'security';
    /**
     * Patient web only, the bar above the page: left out = the person picked on the home page,
     * `null` = no bar, a node = that bar (PatientWebLayout says the same).
     */
    actingFor?: ReactNode;
    /**
     * What the window "your session ends" also shows: `HelpInWindow` on the pages before a booking.
     * `false` = no window on this page: on the emergency page nothing may cover the numbers. The
     * server ends the session all the same.
     */
    sessionWindow?: ReactNode;
    children: ReactNode;
}) {
    const { t } = useI18n();
    // The pages of a booking, read by a health worker beside the patient: the same page in the frame of the staff.
    const isBeside = useBesidePatient();
    const surface = isBeside ? 'admin' : ownSurface;
    const { props } = usePage();
    const picked = usePickedPerson();
    const shared = props as unknown as SharedSignedIn;
    const session = shared.sessionTimeout ?? null;
    const name = shared.auth?.user?.name ?? t('nav.account.no_name');
    const role =
        surface === 'patient_web'
            ? t('auth.role.patient')
            : surface === 'console'
              ? t('auth.role.doctor')
              : t('auth.role.staff');
    const user = {
        name,
        role,
        // Staff and doctors show the masked phone until WP-09 (decision 34): the avatar never
        // builds initials from "*******114"; it shows the role's first letter instead.
        initials: /\p{L}/u.test(name)
            ? undefined
            : (Array.from(role)[0]?.toLocaleUpperCase() ?? ''),
    };
    const common = {
        title,
        nav:
            surface === 'patient_web'
                ? patientMenu(picked, props.doctorNow === true)
                : menus[surface],
        activeKey: isBeside ? 'help-patients' : activeKey,
        user,
        signOutHref: session?.signOutUrl,
    };
    const securityHref =
        menus[surface].find((item) => item.key === 'security')?.href ?? '';
    const body = (
        <>
            <RecoveryCodeBanner securityHref={securityHref} className="mb-4" />
            {isBeside && actingFor ? (
                <div className="mb-4">{actingFor}</div>
            ) : null}
            {children}
            {session && sessionWindow !== false ? (
                <SessionTimeoutDialog {...session}>
                    {sessionWindow}
                </SessionTimeoutDialog>
            ) : null}
        </>
    );

    if (surface === 'patient_web') {
        return (
            <PatientWebLayout {...common} actingFor={actingFor}>
                {body}
            </PatientWebLayout>
        );
    }

    if (surface === 'console') {
        return (
            <ConsoleLayout {...common} search={false}>
                {body}
            </ConsoleLayout>
        );
    }

    return (
        <AdminLayout {...common} search={false}>
            {body}
        </AdminLayout>
    );
}
