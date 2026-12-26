// AD-02 / DC-32 session timeout (plan-WP-07 decision 27, R28) and the signed-in frame of the WP-07
// pages that carries it. The server ends an idle session after the admin's minutes; the dialog
// warns 120 seconds before, and only its "Stay signed in" button calls the keepalive URL (a
// navigation or a form POST also counts as activity, so they restart the clock). When the time is
// up it says so, offers to sign in again and asks the server, which ends the session with that
// question, or says how long it still runs because another tab was used. The frame also shows the one-time "set up your authenticator again" banner after a recovery-code sign-in.
import { router, usePage } from '@inertiajs/react';
import {
    BadgeCheck,
    Banknote,
    CalendarDays,
    CalendarClock,
    Clapperboard,
    FileText,
    House,
    ShieldCheck,
    TimerReset,
    UserRound,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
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
import { ACTIVITY_EVENT, SIGNED_OUT_EVENT } from '@/lib/page-activity';
import { createSessionTimer } from '@/lib/session-timer';
import type { SessionTimer, SessionTimerPhase } from '@/lib/session-timer';
import type { AuthSurface, SessionTimeoutProps } from '@/types/auth-pages';
import { RecoveryCodeBanner } from './recovery-code-banner';

const ASK_MS = 15_000;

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
}: SessionTimeoutProps) {
    const { t } = useI18n();
    const [phase, setPhase] = useState<SessionTimerPhase>('idle');
    const [left, setLeft] = useState<number>(warnBeforeSeconds);
    const timer = useRef<SessionTimer | null>(null);
    const shared = usePage().props as unknown as SharedSignedIn;
    const user = shared.auth?.user?.id ?? null;

    useEffect(() => {
        let isGone = false;
        const askServer = async () => {
            const seconds = await secondsLeftThere(keepaliveUrl, user);

            if (isGone) {
                return;
            }

            if (seconds > 0) {
                clock.start(seconds);
                setPhase(clock.phase());
            } else {
                window.dispatchEvent(new Event(SIGNED_OUT_EVENT));
            }
        };
        const clock = createSessionTimer({
            idleMinutes,
            warnBeforeSeconds,
            onWarn: (seconds) => {
                setLeft(seconds);
                setPhase('warning');
            },
            onTick: setLeft,
            onExpire: () => {
                setPhase('expired');
                void askServer();
            },
        });
        timer.current = clock;
        clock.start();

        // R28: every page visit (a navigation or a form POST) is activity; prefetches are not.
        const active = () => {
            clock.reset();
            setPhase(clock.phase());
        };
        const stop = router.on('navigate', active);
        // Work without a visit says so itself (page-activity.ts), and only what the server counted too.
        window.addEventListener(ACTIVITY_EVENT, active);

        return () => {
            isGone = true;
            stop();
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
            {},
            { preserveScroll: true, preserveState: true },
        );
    };

    const signInAgain = () => {
        // The server ended the session: any visit lands on the sign-in page.
        router.visit(`${window.location.pathname}${window.location.search}`);
    };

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
            />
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
        // WP-08: the Account area (WB-27: profile, family, caregivers, sharing, consents, data rights).
        {
            key: 'account',
            labelKey: 'nav.patient.account',
            icon: UserRound,
            href: '/app/account',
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
        {
            key: 'security',
            labelKey: 'auth.security.title',
            icon: ShieldCheck,
            href: '/console/settings/security',
        },
    ],
    admin: adminNav,
};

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
    surface,
    title,
    activeKey,
    actingFor,
    children,
}: {
    surface: AuthSurface;
    title: string;
    activeKey:
        | 'home'
        | 'account'
        | 'shifts'
        | 'application'
        | 'schedule'
        | 'credentials'
        | 'profile'
        | 'fee-offers'
        | 'videos'
        | 'security';
    /**
     * Patient web only, the bar above the page: left out = the person picked on the home page,
     * `null` = no bar, a node = that bar (PatientWebLayout says the same).
     */
    actingFor?: ReactNode;
    children: ReactNode;
}) {
    const { t } = useI18n();
    const { props } = usePage();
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
        nav: menus[surface],
        activeKey,
        user,
        signOutHref: session?.signOutUrl,
    };
    const securityHref =
        menus[surface].find((item) => item.key === 'security')?.href ?? '';
    const body = (
        <>
            <RecoveryCodeBanner securityHref={securityHref} className="mb-4" />
            {children}
            {session ? <SessionTimeoutDialog {...session} /> : null}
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
