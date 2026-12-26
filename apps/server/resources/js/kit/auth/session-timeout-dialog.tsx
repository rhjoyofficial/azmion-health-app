// AD-02 / DC-32 session timeout (plan-WP-07 decision 27, R28) and the signed-in frame of the WP-07
// pages that carries it. The server ends an idle session after the admin's minutes; the dialog
// warns 120 seconds before, and only its "Stay signed in" button calls the keepalive URL (a
// navigation or a form POST also counts as activity, so they restart the clock). When the time is
// up it says so and offers to sign in again; the server has already ended the session. The frame
// also shows the one-time "set up your authenticator again" banner after a recovery-code sign-in.
import { router, usePage } from '@inertiajs/react';
import {
    BadgeCheck,
    Banknote,
    CalendarDays,
    CalendarClock,
    FileText,
    FolderHeart,
    House,
    ShieldCheck,
    Stethoscope,
    TimerReset,
    UserRound,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { usePickedPerson } from '@/kit/accounts/acting-for-bar';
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
import { createSessionTimer } from '@/lib/session-timer';
import type { SessionTimer, SessionTimerPhase } from '@/lib/session-timer';
import type { SharedPickedPerson } from '@/types/auth';
import type { AuthSurface, SessionTimeoutProps } from '@/types/auth-pages';
import { RecoveryCodeBanner } from './recovery-code-banner';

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
    const timer = useRef<SessionTimer | null>(null);

    useEffect(() => {
        const clock = createSessionTimer({
            idleMinutes,
            warnBeforeSeconds,
            onWarn: (seconds) => {
                setLeft(seconds);
                setPhase('warning');
            },
            onTick: setLeft,
            onExpire: () => setPhase('expired'),
        });
        timer.current = clock;
        clock.start();

        // R28: every page visit (a navigation or a form POST) is activity; prefetches are not.
        const stop = router.on('navigate', () => {
            clock.reset();
            setPhase(clock.phase());
        });

        return () => {
            stop();
            clock.stop();
            timer.current = null;
        };
    }, [idleMinutes, warnBeforeSeconds]);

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
        // The server ended the session: any visit lands on the sign-in page with its notice.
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
        // WP-12: both addresses send on to the person who is picked.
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
        // WP-18: the own records; of the picked person once there is one (patientMenu below).
        {
            key: 'vault',
            labelKey: 'vault_pages.title',
            icon: FolderHeart,
            href: '/app/vault',
            permission: 'vault.records.read',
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
        // WP-12: the own booked consults of a doctor.
        {
            key: 'bookings',
            labelKey: 'nav.console.consults',
            icon: Stethoscope,
            href: '/console/bookings',
            permission: 'booking.intake.read',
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
        // WP-18: the key the page asks for (plan-WP-18 decision 42); an applicant has none.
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

/**
 * "Health records" opens the records of the person picked on the home page, so a paper never lands with
 * somebody else. Without the right there is no entry: it would end on "not found".
 */
function patientMenu(picked: SharedPickedPerson): NavNode[] {
    return menus.patient_web.flatMap((item) => {
        if (item.key !== 'vault' || !picked) {
            return [item];
        }

        return picked.mayReadVault
            ? [{ ...item, href: `/app/people/${picked.personId}/vault` }]
            : [];
    });
}

type SharedSignedIn = {
    auth?: { user?: { name?: string | null } | null } | null;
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
    sessionWindow,
    children,
}: {
    surface: AuthSurface;
    title: string;
    activeKey:
        | 'home'
        | 'book'
        | 'bookings'
        | 'vault'
        | 'account'
        | 'shifts'
        | 'application'
        | 'schedule'
        | 'shared-records'
        | 'credentials'
        | 'profile'
        | 'fee-offers'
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
        nav: surface === 'patient_web' ? patientMenu(picked) : menus[surface],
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
