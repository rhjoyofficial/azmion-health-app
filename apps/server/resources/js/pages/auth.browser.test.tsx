// plan-WP-07 step 5: every WP-07 page in a real browser (Chromium), beside its Figma frame. Each
// page is rendered with props that satisfy types/auth-pages.d.ts, in Bangla and English, at 1440
// and 360 wide, Light, and saved as <FRAME>-<width>-<locale>[-state].png (frame codes from
// evidence/wp-07/figma/frames.md; `KIT_RECORD_EVIDENCE=1` writes them into evidence/wp-07/, a
// normal run into node_modules/.cache/dorodi-evidence/wp-07/). Every shot must fit its width.
// Then the journeys, all as real browser keys and clicks: the code step to the PIN step, the
// session-timeout warning, the step-up dialog, and the keyboard order of the sign-in form.
import { router } from '@inertiajs/react';
import type { ReactElement } from 'react';
import { screen, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { kitCommands } from '@/kit/test/browser-setup';
import AdminEnrol from '@/pages/admin/auth/enrol';
import AdminSecondStep from '@/pages/admin/auth/second-step';
import AdminSetPin from '@/pages/admin/auth/set-pin';
import AdminSignIn from '@/pages/admin/auth/sign-in';
import AdminHome from '@/pages/admin/home';
import AdminSecurity from '@/pages/admin/settings/security';
import ConsoleSecondStep from '@/pages/console/auth/second-step';
import ConsoleSetPin from '@/pages/console/auth/set-pin';
import ConsoleSignIn from '@/pages/console/auth/sign-in';
import ConsoleHome from '@/pages/console/home';
import ConsoleSecurity from '@/pages/console/settings/security';
import MessageLog from '@/pages/dev/messages';
import ForgotPin from '@/pages/patient/auth/forgot-pin';
import RenewConsent from '@/pages/patient/auth/renew-consent';
import PatientSecondStep from '@/pages/patient/auth/second-step';
import PatientSignIn from '@/pages/patient/auth/sign-in';
import SignUpConsent from '@/pages/patient/auth/sign-up-consent';
import SignUpDetails from '@/pages/patient/auth/sign-up-details';
import PatientHome from '@/pages/patient/home';
import PatientSecurity from '@/pages/patient/settings/security';
import Freeze from '@/pages/website/freeze';
import type {
    AuthSurface,
    ConsentDocument,
    DeviceRow,
    MessageLogPageProps,
    SecondStepPageProps,
    SecurityPageProps,
    SessionTimeoutProps,
    SignInPageProps,
} from '@/types/auth-pages';
import type { Locale } from '@/types/ui-kit';

// The router methods are vi.fn() mocks (browser-setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router).post;

afterEach(() => {
    vi.useRealTimers();
    post.mockReset();
});

// ---------------------------------------------------------------- props (auth-pages.d.ts)

const words = {
    en: {
        patientName: 'Rahima Begum',
        required: 'Terms, privacy, recording and AI notes',
        requiredBody: [
            'DRAFT: the lawyer has not signed this text off yet.',
            'Calls with the doctor are recorded, and the AI helper writes notes for the doctor.',
        ],
        optional: 'Improvement and offers',
        optionalBody: [
            'We may use your answers to improve Dorodi and send you offers.',
        ],
        change: 'Recordings are now kept for 90 days.',
        smsBody: (code: string) =>
            `Your Dorodi code is ${code}. It works for 5 minutes. Never share it.`,
        roles: [
            { code: 'ADM', name: 'Admin' },
            { code: 'ML', name: 'Medical lead' },
        ],
        districts: [
            { id: 'd1', name: 'Barguna' },
            { id: 'd2', name: 'Dhaka' },
        ],
        upazilas: [
            { id: 'u1', districtId: 'd1', name: 'Amtali' },
            { id: 'u2', districtId: 'd2', name: 'Savar' },
        ],
        comingIn: 'Your appointments and records come in a later release.',
    },
    bn: {
        patientName: 'রহিমা বেগম',
        required: 'শর্তাবলি, গোপনীয়তা, কল রেকর্ড ও AI নোট',
        requiredBody: [
            'খসড়া: আইনজীবী এখনো এই লেখা অনুমোদন করেননি।',
            'ডাক্তারের সাথে কল রেকর্ড হয়, আর AI সহকারী ডাক্তারের জন্য নোট লেখে।',
        ],
        optional: 'উন্নয়ন ও অফার',
        optionalBody: [
            'দরদী ভালো করতে ও অফার পাঠাতে আমরা আপনার উত্তর ব্যবহার করতে পারি।',
        ],
        change: 'রেকর্ড এখন 90 দিন রাখা হয়।',
        smsBody: (code: string) =>
            `আপনার দরদী কোড ${code}। এটি 5 মিনিট কাজ করবে। কাউকে দেবেন না।`,
        roles: [
            { code: 'ADM', name: 'অ্যাডমিন' },
            { code: 'ML', name: 'মেডিকেল লিড' },
        ],
        districts: [
            { id: 'd1', name: 'বরগুনা' },
            { id: 'd2', name: 'ঢাকা' },
        ],
        upazilas: [
            { id: 'u1', districtId: 'd1', name: 'আমতলী' },
            { id: 'u2', districtId: 'd2', name: 'সাভার' },
        ],
        comingIn: 'আপনার অ্যাপয়েন্টমেন্ট ও রেকর্ড পরের রিলিজে আসবে।',
    },
} as const;

const prefix: Record<AuthSurface, string> = {
    patient_web: '/app',
    console: '/console',
    admin: '/admin',
};

function signIn(
    surface: AuthSurface,
    over: Partial<SignInPageProps> = {},
): SignInPageProps {
    const at = prefix[surface];

    return {
        surface,
        step: 'phone',
        phoneMasked: null,
        codeLength: 6,
        resendAfterSeconds: 45,
        codeValidMinutes: 5,
        problem: null,
        devMessagesUrl: '/dev/messages',
        accounts: null,
        notice: null,
        actions: {
            sendCode: `${at}/sign-in/code`,
            verifyCode: `${at}/sign-in/verify`,
            changeNumber: `${at}/sign-in/change-number`,
            chooseAccount: null,
            forgotPin: surface === 'patient_web' ? '/app/pin/forgot' : null,
        },
        ...over,
    };
}

function secondStep(
    surface: AuthSurface,
    over: Partial<SecondStepPageProps> = {},
): SecondStepPageProps {
    const at = prefix[surface];

    return {
        surface,
        method: surface === 'patient_web' ? 'pin' : 'totp',
        recoveryAllowed: surface !== 'patient_web',
        phoneMasked: '*******000',
        problem: null,
        state: 'ready',
        actions: {
            submit: `${at}/sign-in/second-step`,
            forgotPin: surface === 'patient_web' ? '/app/pin/forgot' : null,
            cancel: `${at}/sign-in/cancel`,
        },
        ...over,
    };
}

const devices: DeviceRow[] = [
    {
        id: 'dev-1',
        name: 'Chrome on Windows',
        app: 'web',
        platform: 'web',
        isThisDevice: true,
        state: 'signed_in',
        lastSeenAt: '2026-12-15T04:00:00Z',
        signedInAt: '2026-12-15T03:55:00Z',
        ipMasked: '103.12.45.x',
    },
    {
        id: 'dev-2',
        name: 'Dorodi app on Android',
        app: 'patient_app',
        platform: 'android',
        isThisDevice: false,
        state: 'signed_in',
        lastSeenAt: '2026-12-14T10:00:00Z',
        signedInAt: '2026-12-01T10:00:00Z',
        ipMasked: null,
    },
];

function security(
    surface: AuthSurface,
    over: Partial<SecurityPageProps> = {},
): SecurityPageProps {
    const at = prefix[surface];
    const staff = surface !== 'patient_web';
    const rows = devices.map((row) =>
        row.isThisDevice || surface === 'patient_web'
            ? row
            : {
                  ...row,
                  name:
                      surface === 'console'
                          ? 'Dorodi Doctor app on Android'
                          : 'Firefox on Android',
                  app:
                      surface === 'console'
                          ? ('doctor_app' as const)
                          : ('web' as const),
              },
    );

    return {
        surface,
        phoneMasked: '*******000',
        twoStep: {
            enabled: true,
            method: 'pin',
            mayDisable: surface !== 'admin',
            totpAvailable: staff,
            totpRecommended: surface === 'admin',
            recoveryCodesLeft: null,
        },
        devices: rows,
        stepUpMinutes: 10,
        recoveryCodes: null,
        totpEnrolment: null,
        phoneChange: null,
        problem: null,
        actions: {
            disableTwoStep: `${at}/settings/two-step/disable`,
            enableTwoStep: `${at}/settings/two-step/enable`,
            enableTwoStepCode: `${at}/settings/two-step/enable/code`,
            changePin: `${at}/settings/pin`,
            revokeDevice: { 'dev-2': `${at}/settings/devices/dev-2` },
            signOutOthers: `${at}/settings/devices/sign-out-others`,
            startPhoneChange: `${at}/settings/phone`,
            totpStart: staff ? `${at}/settings/totp` : null,
            totpConfirm: staff ? `${at}/settings/totp/confirm` : null,
            recoveryCodes: staff ? `${at}/settings/recovery-codes` : null,
            switchToPin: staff ? `${at}/settings/totp/switch-to-pin` : null,
            stepUp: `${at}/step-up`,
        },
        ...over,
    };
}

function documents(locale: Locale): ConsentDocument[] {
    const w = words[locale];

    return [
        {
            key: 'signup_required',
            version: 1,
            locale,
            required: true,
            title: w.required,
            body: [...w.requiredBody],
            isDraft: true,
        },
        {
            key: 'signup_optional',
            version: 1,
            locale,
            required: false,
            title: w.optional,
            body: [...w.optionalBody],
            isDraft: true,
        },
    ];
}

function messageLog(locale: Locale): MessageLogPageProps {
    return {
        rows: [
            {
                id: 'm1',
                channel: 'sms',
                toMasked: '*******000',
                purpose: 'otp.sign_in',
                sentAt: '2026-12-15T04:58:00Z',
                body: words[locale].smsBody('482913'),
            },
            {
                id: 'm2',
                channel: 'sms',
                toMasked: '*******114',
                purpose: 'otp.staff_sign_in',
                sentAt: '2026-12-15T04:41:00Z',
                body: words[locale].smsBody('730215'),
            },
            {
                id: 'm3',
                channel: 'sms',
                toMasked: '*******114',
                purpose: 'security.new_sign_in',
                sentAt: '2026-12-15T04:42:00Z',
                body:
                    locale === 'bn'
                        ? 'একটি নতুন ডিভাইসে আপনার দরদী অ্যাকাউন্টে সাইন ইন হয়েছে।'
                        : 'Someone signed in to your Dorodi account on a new device.',
            },
        ],
        phoneFilter: null,
        actions: { search: '/dev/messages' },
    };
}

const totp = {
    // A real QR-like picture is not needed for the layout: a small square SVG.
    qrDataUri:
        'data:image/svg+xml;base64,PHN2ZyB4bWxucz0naHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmcnIHZpZXdCb3g9JzAgMCAyMSAyMSc+PHJlY3Qgd2lkdGg9JzIxJyBoZWlnaHQ9JzIxJyBmaWxsPScjZmZmJy8+PHJlY3QgeD0nMScgeT0nMScgd2lkdGg9JzcnIGhlaWdodD0nNycvPjxyZWN0IHg9JzEzJyB5PScxJyB3aWR0aD0nNycgaGVpZ2h0PSc3Jy8+PHJlY3QgeD0nMScgeT0nMTMnIHdpZHRoPSc3JyBoZWlnaHQ9JzcnLz48L3N2Zz4=',
    secretText: 'JBSW Y3DP EHPK 3PXP',
    issuer: 'Dorodi',
    accountLabel: '*******114',
};

const session: SessionTimeoutProps = {
    idleMinutes: 30,
    warnBeforeSeconds: 120,
    keepaliveUrl: '/session/keepalive',
    signOutUrl: '/sign-out',
};

/** The shared props of a signed-in page on each surface (decision 34: staff show the masked phone). */
function signedIn(
    surface: AuthSurface,
    locale: Locale,
    timeout?: SessionTimeoutProps,
): Record<string, unknown> {
    const patient = surface === 'patient_web';

    return {
        auth: {
            user: {
                id: 'u1',
                name: patient ? words[locale].patientName : '*******114',
                account_kind: patient
                    ? 'patient'
                    : surface === 'console'
                      ? 'doctor'
                      : 'staff',
                roles: patient
                    ? ['PAT']
                    : surface === 'console'
                      ? ['DOC']
                      : ['ADM', 'ML'],
                active_role: surface === 'admin' ? 'ADM' : null,
            },
            // The admin menu is the registry: an item shows only with its permission key.
            permissions:
                surface === 'admin'
                    ? [
                          'foundation.menus.read_own',
                          'accounts.security.manage_own',
                      ]
                    : [],
        },
        sampleMode: surface === 'admin',
        sessionTimeout: timeout ?? null,
    };
}

// ---------------------------------------------------------------- the screenshot table

type Shot = {
    /** Figma frame code (frames.md), or a name for a page with no frame. */
    frame: string;
    state?: string;
    /**
     * A sign-in page with the photo panel (owner decision 14 Dec 2026, WB-14, DC-01, AD-01):
     * shown with its photo loaded at 1440, absent at 360. Every other page has no panel.
     */
    panel?: boolean;
    /** Default: both languages. Extra states: the frame's own language (WB bn, DC and AD en). */
    locales?: Locale[];
    url: string;
    shared?: (locale: Locale) => Record<string, unknown>;
    render: (locale: Locale) => ReactElement;
    /** Brings the page to the state after it rendered (a click, a timer). */
    before?: () => void;
    after?: (locale: Locale) => Promise<void>;
};

/** Moves the fake clock of the session timer, then gives the real timers back. */
function idleFor(minutes: number) {
    vi.advanceTimersByTime(minutes * 60_000);
    vi.useRealTimers();
}

const fakeClock = () =>
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });

const shots: Shot[] = [
    // WB-14 sign in / sign up (phone, then the code)
    {
        frame: 'WB-14',
        panel: true,
        state: 'phone',
        url: '/app/sign-in',
        render: () => <PatientSignIn {...signIn('patient_web')} />,
    },
    {
        frame: 'WB-14',
        panel: true,
        url: '/app/sign-in',
        render: () => (
            <PatientSignIn
                {...signIn('patient_web', {
                    step: 'code',
                    phoneMasked: '*******000',
                })}
            />
        ),
    },
    {
        frame: 'WB-14',
        panel: true,
        state: 'validation',
        locales: ['bn'],
        url: '/app/sign-in',
        render: () => (
            <PatientSignIn
                {...signIn('patient_web', {
                    step: 'code',
                    phoneMasked: '*******000',
                    problem: { code: 'code_invalid', triesLeft: 2 },
                })}
            />
        ),
    },
    {
        frame: 'WB-14',
        panel: true,
        state: 'error',
        locales: ['bn'],
        url: '/app/sign-in',
        render: () => (
            <PatientSignIn
                {...signIn('patient_web', {
                    problem: { code: 'sms_unavailable' },
                })}
            />
        ),
    },
    {
        frame: 'WB-14',
        state: 'forgot-pin',
        url: '/app/pin/forgot',
        render: () => (
            <ForgotPin
                step="new_pin"
                phoneMasked="*******000"
                codeLength={6}
                pinLength={6}
                resendAfterSeconds={0}
                problem={null}
                devMessagesUrl={null}
                actions={{
                    sendCode: '/app/pin/forgot/code',
                    verifyCode: '/app/pin/forgot/verify',
                    setPin: '/app/pin/forgot/pin',
                    signIn: '/app/sign-in',
                }}
            />
        ),
    },
    // WB-15 sign-up consent, then the details step and the re-consent variant
    {
        frame: 'WB-15',
        url: '/app/sign-up/consent',
        render: (locale) => (
            <SignUpConsent
                phoneMasked="*******000"
                documents={documents(locale)}
                problem={null}
                actions={{
                    submit: '/app/sign-up/consent',
                    cancel: '/app/sign-up/cancel',
                }}
            />
        ),
    },
    {
        frame: 'WB-15',
        state: 'validation',
        locales: ['bn'],
        url: '/app/sign-up/consent',
        render: (locale) => (
            <SignUpConsent
                phoneMasked="*******000"
                documents={documents(locale)}
                problem={{ code: 'consent_required' }}
                actions={{
                    submit: '/app/sign-up/consent',
                    cancel: '/app/sign-up/cancel',
                }}
            />
        ),
    },
    {
        frame: 'WB-15',
        state: 'details',
        url: '/app/sign-up/details',
        render: (locale) => (
            <SignUpDetails
                phoneMasked="*******000"
                ownAccountAge={18}
                districts={[...words[locale].districts]}
                upazilas={[...words[locale].upazilas]}
                sexes={['female', 'male', 'other']}
                languages={['bn', 'en']}
                pinLength={6}
                takesInvites
                problem={null}
                actions={{
                    submit: '/app/sign-up/details',
                    back: '/app/sign-up/back',
                }}
            />
        ),
    },
    {
        frame: 'WB-15',
        state: 'renew',
        url: '/app/consent/renew',
        render: (locale) => (
            <RenewConsent
                documents={documents(locale).map((document) => ({
                    ...document,
                    version: 2,
                    changes: [words[locale].change],
                }))}
                dataRightsUrl="/app/data-rights"
                problem={null}
                actions={{ submit: '/app/consent/renew' }}
            />
        ),
    },
    // WB-16 second step on a new browser (the 6-digit PIN, decision 10)
    {
        frame: 'WB-16',
        url: '/app/sign-in/second-step',
        render: () => <PatientSecondStep {...secondStep('patient_web')} />,
    },
    {
        frame: 'WB-16',
        state: 'validation',
        locales: ['bn'],
        url: '/app/sign-in/second-step',
        render: () => (
            <PatientSecondStep
                {...secondStep('patient_web', {
                    problem: { code: 'pin_invalid' },
                })}
            />
        ),
    },
    {
        frame: 'WB-16',
        state: 'locked',
        locales: ['bn'],
        url: '/app/sign-in/second-step',
        render: () => (
            <PatientSecondStep
                {...secondStep('patient_web', {
                    state: 'locked',
                    problem: { code: 'pin_locked', minutes: 15 },
                })}
            />
        ),
    },
    // WB-27 account settings, the security part
    {
        frame: 'WB-27',
        url: '/app/settings/security',
        shared: (locale) => signedIn('patient_web', locale),
        render: () => <PatientSecurity {...security('patient_web')} />,
    },
    {
        frame: 'WB-27',
        state: 'validation',
        locales: ['bn'],
        url: '/app/settings/security',
        shared: (locale) => signedIn('patient_web', locale),
        render: () => <PatientSecurity {...security('patient_web')} />,
        after: async (locale) => {
            await userEvent.click(
                screen.getByRole('button', {
                    name: locale === 'bn' ? 'পিন বদলান' : 'Change PIN',
                }),
            );
            await typeInto(0, '135790');
            await typeInto(1, '246813');
            await typeInto(2, '246831');
            await userEvent.keyboard('{Enter}');
        },
    },
    {
        frame: 'WB-27',
        state: 'home',
        locales: ['bn'],
        url: '/app',
        shared: (locale) => signedIn('patient_web', locale),
        render: (locale) => <PatientHome comingIn={words[locale].comingIn} />,
    },
    // DC-01 doctor sign in and the second step
    {
        frame: 'DC-01',
        panel: true,
        state: 'phone',
        url: '/console/sign-in',
        render: () => <ConsoleSignIn {...signIn('console')} />,
    },
    {
        frame: 'DC-01',
        panel: true,
        url: '/console/sign-in/second-step',
        render: () => <ConsoleSecondStep {...secondStep('console')} />,
    },
    {
        frame: 'DC-01',
        panel: true,
        state: 'validation',
        locales: ['en'],
        url: '/console/sign-in/second-step',
        render: () => (
            <ConsoleSecondStep
                {...secondStep('console', {
                    problem: { code: 'totp_invalid' },
                })}
            />
        ),
    },
    {
        frame: 'DC-01',
        panel: true,
        state: 'error',
        locales: ['en'],
        url: '/console/sign-in/second-step',
        render: () => (
            <ConsoleSecondStep
                {...secondStep('console', {
                    state: 'locked',
                    problem: { code: 'pin_locked', minutes: 15 },
                })}
            />
        ),
    },
    {
        frame: 'DC-01',
        state: 'set-pin',
        url: '/console/sign-in/set-pin',
        render: () => (
            <ConsoleSetPin
                surface="console"
                pinLength={6}
                problem={null}
                actions={{
                    submit: '/console/sign-in/gates/set-pin',
                    cancel: '/console/sign-in/cancel',
                }}
            />
        ),
    },
    // DC-30 doctor settings (security)
    {
        frame: 'DC-30',
        url: '/console/settings/security',
        shared: (locale) => signedIn('console', locale),
        render: () => <ConsoleSecurity {...security('console')} />,
    },
    {
        frame: 'DC-30',
        state: 'role-required',
        locales: ['en'],
        url: '/console/settings/security',
        shared: (locale) => signedIn('console', locale),
        render: () => (
            <ConsoleSecurity
                {...security('console', {
                    twoStep: {
                        enabled: true,
                        method: 'totp',
                        mayDisable: false,
                        totpAvailable: true,
                        totpRecommended: false,
                        recoveryCodesLeft: 6,
                    },
                })}
            />
        ),
    },
    {
        frame: 'DC-30',
        state: 'home',
        locales: ['en'],
        url: '/console',
        shared: (locale) => signedIn('console', locale),
        render: () => <ConsoleHome day={null} />,
    },
    // DC-32 session ended (the doctor was away past the idle limit)
    {
        frame: 'DC-32',
        url: '/console/settings/security',
        shared: (locale) => signedIn('console', locale, session),
        before: fakeClock,
        render: () => <ConsoleSecurity {...security('console')} />,
        after: async () => {
            idleFor(30);
            await expect
                .poll(() => screen.queryByRole('dialog'))
                .not.toBeNull();
        },
    },
    // AD-01 staff sign in and the second step
    {
        frame: 'AD-01',
        panel: true,
        state: 'step1',
        url: '/admin/sign-in',
        render: () => (
            <AdminSignIn
                {...signIn('admin', {
                    step: 'code',
                    phoneMasked: '*******114',
                })}
            />
        ),
    },
    {
        frame: 'AD-01',
        panel: true,
        url: '/admin/sign-in/second-step',
        render: () => (
            <AdminSecondStep
                {...secondStep('admin', { phoneMasked: '*******114' })}
            />
        ),
    },
    {
        frame: 'AD-01',
        panel: true,
        state: 'validation',
        locales: ['en'],
        url: '/admin/sign-in/second-step',
        render: () => (
            <AdminSecondStep
                {...secondStep('admin', {
                    phoneMasked: '*******114',
                    problem: { code: 'totp_invalid' },
                })}
            />
        ),
    },
    {
        frame: 'AD-01',
        panel: true,
        state: 'error-locked',
        locales: ['en'],
        url: '/admin/sign-in/second-step',
        render: () => (
            <AdminSecondStep
                {...secondStep('admin', {
                    phoneMasked: '*******114',
                    state: 'locked',
                    problem: { code: 'pin_locked', minutes: 30 },
                })}
            />
        ),
    },
    {
        frame: 'AD-01',
        panel: true,
        state: 'choose-account',
        locales: ['en'],
        url: '/admin/sign-in',
        render: (locale) => (
            <AdminSignIn
                {...signIn('admin', {
                    step: 'choose_account',
                    phoneMasked: '*******114',
                    accounts: [
                        {
                            kind: 'staff',
                            label: locale === 'bn' ? 'স্টাফ' : 'Staff',
                        },
                        {
                            kind: 'partner',
                            label: locale === 'bn' ? 'পার্টনার' : 'Partner',
                        },
                    ],
                    actions: {
                        ...signIn('admin').actions,
                        chooseAccount: '/admin/sign-in/account',
                    },
                })}
            />
        ),
    },
    {
        frame: 'AD-01',
        state: 'set-pin',
        locales: ['en'],
        url: '/admin/sign-in/set-pin',
        render: () => (
            <AdminSetPin
                surface="admin"
                pinLength={6}
                problem={null}
                actions={{
                    submit: '/admin/sign-in/gates/set-pin',
                    cancel: '/admin/sign-in/cancel',
                }}
            />
        ),
    },
    {
        frame: 'AD-01',
        state: 'enrol',
        url: '/admin/sign-in/enrol',
        render: () => (
            <AdminEnrol
                surface="admin"
                totp={totp}
                problem={null}
                actions={{
                    submit: '/admin/sign-in/gates/enrol',
                    cancel: '/admin/sign-in/cancel',
                }}
            />
        ),
    },
    // AD-02 session timeout: the warning, then signed out (dialog and the sign-in notice)
    {
        frame: 'AD-02',
        state: 'warning',
        url: '/admin/settings/security',
        shared: (locale) => signedIn('admin', locale, session),
        before: fakeClock,
        render: () => <AdminSecurity {...security('admin')} />,
        after: async () => {
            idleFor(28);
            await expect
                .poll(() => screen.queryByRole('dialog'))
                .not.toBeNull();
        },
    },
    {
        frame: 'AD-02',
        state: 'signed-out',
        url: '/admin/settings/security',
        shared: (locale) => signedIn('admin', locale, session),
        before: fakeClock,
        render: () => <AdminSecurity {...security('admin')} />,
        after: async () => {
            idleFor(30);
            await expect
                .poll(() => screen.queryByRole('dialog'))
                .not.toBeNull();
        },
    },
    {
        frame: 'AD-02',
        panel: true,
        state: 'signed-out-notice',
        locales: ['en'],
        url: '/admin/sign-in',
        render: () => (
            <AdminSignIn {...signIn('admin', { notice: 'signed_out_idle' })} />
        ),
    },
    // AD-03 role home, and the staff security page
    {
        frame: 'AD-03',
        url: '/admin',
        shared: (locale) => signedIn('admin', locale),
        render: (locale) => (
            <AdminHome
                roles={[...words[locale].roles]}
                activeRole="ADM"
                actions={{ setActiveRole: '/admin/active-role' }}
                lateEmergencies={null}
            />
        ),
    },
    {
        frame: 'AD-03',
        state: 'security',
        url: '/admin/settings/security',
        shared: (locale) => signedIn('admin', locale),
        render: () => <AdminSecurity {...security('admin')} />,
    },
    // AD-61 message log (developer PC only)
    {
        frame: 'AD-61',
        url: '/dev/messages',
        shared: (locale) => signedIn('admin', locale),
        render: (locale) => <MessageLog {...messageLog(locale)} />,
    },
    {
        frame: 'AD-61',
        state: 'empty',
        locales: ['en'],
        url: '/dev/messages',
        shared: (locale) => signedIn('admin', locale),
        render: (locale) => <MessageLog {...messageLog(locale)} rows={[]} />,
    },
    // The freeze link page (R12) has no Figma frame.
    {
        frame: 'FREEZE',
        state: 'confirm',
        url: '/freeze/token',
        render: () => (
            <Freeze
                state="confirm"
                actions={{ confirm: '/freeze/token', home: '/' }}
            />
        ),
    },
    {
        frame: 'FREEZE',
        state: 'done',
        locales: ['bn'],
        url: '/freeze/token',
        render: () => (
            <Freeze state="done" actions={{ confirm: null, home: '/' }} />
        ),
    },
];

/** Types digits into the n-th PIN or code field on the page (one real input each). */
async function typeInto(index: number, digits: string): Promise<void> {
    const inputs = [
        ...document.querySelectorAll<HTMLInputElement>(
            'input[inputmode="numeric"]',
        ),
    ];
    await userEvent.click(inputs[index]!);
    await userEvent.keyboard(digits);
}

/** The photo panel of the page and its photo, if the page has one. */
function photoPanel(): {
    panel: HTMLElement | null;
    image: HTMLImageElement | null;
} {
    const panel = document.querySelector<HTMLElement>('[data-photo-panel]');

    return {
        panel,
        image: panel?.querySelector<HTMLImageElement>('picture > img') ?? null,
    };
}

/**
 * A sign-in page shows its photo panel from 1024 px, with the photo decoded before the shot, and
 * hides it on a phone (display none, so the lazy photo is never fetched there). Other pages have
 * no panel at all.
 */
async function expectPhotoPanel(expected: boolean, width: number) {
    const { panel, image } = photoPanel();

    if (!expected) {
        expect(panel).toBeNull();

        return;
    }

    expect(panel).not.toBeNull();
    expect(image).not.toBeNull();

    if (width < 1024) {
        expect(getComputedStyle(panel!).display).toBe('none');

        return;
    }

    expect(getComputedStyle(panel!).display).toBe('flex');
    expect(panel!.getBoundingClientRect().width).toBeGreaterThan(400);
    await expect
        .poll(() => image!.complete && image!.naturalWidth > 0, {
            timeout: 10_000,
        })
        .toBe(true);
    await image!.decode();
}

/** The innermost elements that reach past the right edge (named in a failure). */
function pastTheEdge(): string[] {
    const edge = document.documentElement.clientWidth + 0.5;
    // A wide table inside its own sideways scroll region (AD-61 at 360) is allowed: the region
    // fits, its content scrolls.
    const inScroller = (element: HTMLElement) => {
        for (
            let parent = element.parentElement;
            parent && parent !== document.body;
            parent = parent.parentElement
        ) {
            const overflow = getComputedStyle(parent).overflowX;

            if (overflow === 'auto' || overflow === 'scroll') {
                return parent.getBoundingClientRect().right <= edge;
            }
        }

        return false;
    };
    const past = [...document.body.querySelectorAll<HTMLElement>('*')].filter(
        (element) =>
            element.getBoundingClientRect().right > edge &&
            !inScroller(element),
    );

    return past
        .filter(
            (element) =>
                !past.some(
                    (other) => other !== element && element.contains(other),
                ),
        )
        .map(
            (element) =>
                `${element.tagName.toLowerCase()} "${element.textContent?.slice(0, 40) ?? ''}" right=${Math.round(element.getBoundingClientRect().right)}`,
        );
}

/** A full-page shot: the viewport grows to the page height, then the PNG goes to evidence/wp-07. */
async function shoot(name: string, width: number): Promise<void> {
    let height = 0;

    for (let round = 0; round < 3; round++) {
        const next = Math.max(
            900,
            Math.ceil(document.documentElement.scrollHeight),
        );

        if (next === height) {
            break;
        }

        height = next;
        await page.viewport(width, height);
        await expect.poll(() => window.innerHeight).toBe(height);
    }

    const png = await page.screenshot({ base64: true, save: false });
    await kitCommands.writeEvidence(name, png, 'base64', 'wp-07');
}

const runs = shots.flatMap((shot) =>
    (shot.locales ?? (['bn', 'en'] as const)).flatMap((locale) =>
        [1440, 360].map((width) => ({
            shot,
            locale,
            width,
            name: `${shot.frame}-${width}-${locale}${shot.state ? `-${shot.state}` : ''}.png`,
        })),
    ),
);

// Runs before the shots, so no sign-in photo is in the browser yet.
describe('sign-in photo panel (owner decision 14 Dec 2026)', () => {
    const photoRequests = () =>
        performance
            .getEntriesByType('resource')
            .map((entry) => entry.name)
            .filter((name) => name.includes('/images/sign-in/'));

    it('a phone (360) never fetches the photo; 1440 fetches one AVIF of the surface, after the page rendered', async () => {
        await page.viewport(360, 900);
        const view = await renderKitPage(
            <ConsoleSignIn {...signIn('console')} />,
            { locale: 'en', url: '/console/sign-in' },
        );
        // Two frames and a pause: a lazy photo would have started by now.
        await new Promise((resolve) => requestAnimationFrame(resolve));
        await new Promise((resolve) => setTimeout(resolve, 300));

        expect(getComputedStyle(photoPanel().panel!).display).toBe('none');
        expect(photoRequests()).toEqual([]);

        await page.viewport(1440, 900);
        await expect.poll(() => photoRequests().length).toBe(1);
        expect(photoRequests()[0]).toMatch(
            /\/images\/sign-in\/console-(720|1064)\.avif$/,
        );
        view.unmount();
    });

    /** Visible brand logos at the top of the page: in the top bar and in the photo panel. */
    const visibleLogos = (where: 'top bar' | 'panel' | 'both') => {
        const scopes = [
            ...(where === 'panel'
                ? []
                : [...document.querySelectorAll('header')]),
            ...(where === 'top bar'
                ? []
                : [...document.querySelectorAll('[data-photo-panel]')]),
        ];

        return scopes
            .flatMap((scope) => [
                ...scope.querySelectorAll<HTMLImageElement>(
                    'img[src*="/brand/"]',
                ),
            ])
            .filter((logo) => logo.checkVisibility()).length;
    };

    it.each([
        [
            'WB-14',
            () => <PatientSignIn {...signIn('patient_web')} />,
            '/app/sign-in',
        ],
        [
            'DC-01',
            () => <ConsoleSignIn {...signIn('console')} />,
            '/console/sign-in',
        ],
        ['AD-01', () => <AdminSignIn {...signIn('admin')} />, '/admin/sign-in'],
    ] as const)(
        '%s shows exactly one logo at 1440 (the panel beside it never repeats the top bar) and the top-bar logo at 360',
        async (_frame, render, url) => {
            await page.viewport(1440, 900);
            const view = await renderKitPage(render(), { locale: 'en', url });
            expect(visibleLogos('both')).toBe(1);

            await page.viewport(360, 900);
            await expect.poll(() => visibleLogos('top bar')).toBe(1);
            view.unmount();
        },
    );
});

describe('WP-07 pages beside their Figma frames (Light)', () => {
    it.each(runs)(
        '$name fits its width and is shot',
        async ({ shot, locale, width, name }) => {
            await page.viewport(width, 900);
            shot.before?.();
            await renderKitPage(shot.render(locale), {
                locale,
                url: shot.url,
                props: shot.shared?.(locale) ?? {},
            });
            await shot.after?.(locale);
            await expectPhotoPanel(shot.panel === true, width);

            expect(pastTheEdge()).toEqual([]);
            expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(
                width,
            );

            await shoot(name, width);
        },
    );
});

// ---------------------------------------------------------------- journeys

describe('journeys (real keys in Chromium)', () => {
    it('code step to PIN step: the six digits post the code, the server answers with the PIN step, the PIN posts', async () => {
        await page.viewport(1440, 900);
        const view = await renderKitPage(
            <PatientSignIn
                {...signIn('patient_web', {
                    step: 'code',
                    phoneMasked: '*******000',
                })}
            />,
            { locale: 'en', url: '/app/sign-in' },
        );

        await userEvent.click(screen.getByLabelText(/Enter the 6-digit code/));
        await userEvent.keyboard('482913');

        // The sixth digit sends the code (no button press needed).
        await expect.poll(() => post.mock.calls.length).toBe(1);
        expect(post.mock.calls[0]?.[0]).toBe('/app/sign-in/verify');
        expect(post.mock.calls[0]?.[1]).toEqual({ code: '482913' });

        // The server answers with the second step: a new page.
        view.unmount();
        await renderKitPage(
            <PatientSecondStep {...secondStep('patient_web')} />,
            {
                locale: 'en',
                url: '/app/sign-in/second-step',
            },
        );

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Enter your PIN',
        );
        // The section is named by the h1 with the same words: the field is the one real input.
        await typeInto(0, '135790');
        await userEvent.keyboard('{Enter}');

        await expect.poll(() => post.mock.calls.length).toBe(2);
        expect(post.mock.calls[1]?.[0]).toBe('/app/sign-in/second-step');
        expect(post.mock.calls[1]?.[1]).toEqual({ pin: '135790' });
        // The PIN never shows as text on the page (a password field).
        expect(document.body.textContent).not.toContain('135790');
    });

    it('session timeout: the warning opens 2 minutes before the end; Stay signed in calls the keepalive URL', async () => {
        await page.viewport(1440, 900);
        fakeClock();
        await renderKitPage(<AdminSecurity {...security('admin')} />, {
            locale: 'en',
            url: '/admin/settings/security',
            props: signedIn('admin', 'en', session),
        });

        vi.advanceTimersByTime(28 * 60_000 - 1000);
        await expect.poll(() => screen.queryByRole('dialog')).toBeNull();
        idleFor(1 / 60);

        const dialog = await screen.findByRole('dialog');
        expect(dialog).toHaveTextContent('Your session ends in 2 minutes');
        // Focus moves into the dialog.
        expect(dialog.contains(document.activeElement)).toBe(true);

        await userEvent.click(
            within(dialog).getByRole('button', { name: 'Stay signed in' }),
        );

        await expect.poll(() => screen.queryByRole('dialog')).toBeNull();
        expect(post).toHaveBeenCalledWith(
            '/session/keepalive',
            { user: 'u1' },
            expect.anything(),
        );
    });

    it('step-up: a sensitive action asked for a fresh second step opens the dialog; the PIN is checked, then the same action is sent again', async () => {
        await page.viewport(1440, 900);
        post.mockImplementation((url, _data, options) => {
            const answer =
                url === '/console/settings/totp' &&
                post.mock.calls.filter(([called]) => called === url).length ===
                    1
                    ? { props: { problem: { code: 'step_up_required' } } }
                    : { props: { problem: null } };
            (options?.onSuccess as ((page: unknown) => void) | undefined)?.(
                answer,
            );
            options?.onFinish?.({} as never);
        });
        await renderKitPage(<ConsoleSecurity {...security('console')} />, {
            locale: 'en',
            url: '/console/settings/security',
            props: signedIn('console', 'en'),
        });

        await userEvent.click(
            screen.getByRole('button', { name: 'Set up an authenticator app' }),
        );

        const dialog = await screen.findByRole('alertdialog');
        expect(dialog).toHaveTextContent('Confirm it is you');
        await userEvent.click(within(dialog).getByLabelText(/Enter your PIN/));
        await userEvent.keyboard('135790');

        await expect
            .poll(() => post.mock.calls.map(([url]) => url))
            .toEqual([
                '/console/settings/totp',
                '/console/step-up',
                '/console/settings/totp',
            ]);
        expect(post.mock.calls[1]?.[1]).toEqual({ pin: '135790' });
        await expect.poll(() => screen.queryByRole('alertdialog')).toBeNull();
    });

    it.each([
        {
            locale: 'en' as const,
            phone: 'Phone number',
            send: 'Send code',
            forgot: 'Forgot PIN?',
        },
        {
            locale: 'bn' as const,
            phone: 'ফোন নম্বর',
            send: 'কোড পাঠান',
            forgot: 'পিন ভুলে গেছেন?',
        },
    ])(
        'keyboard order of the sign-in form, $locale: phone, Send code, Forgot PIN, and back',
        async ({ locale, phone, send, forgot }) => {
            await page.viewport(1440, 900);
            await renderKitPage(<PatientSignIn {...signIn('patient_web')} />, {
                locale,
                url: '/app/sign-in',
            });

            // The first Tab from the top of the page is the skip link. A page that follows another one has the focus on its heading,
            // and after a mere blur() Tab would go on from there.
            document.body.tabIndex = -1;
            document.body.focus();
            document.body.removeAttribute('tabindex');
            await userEvent.keyboard('{Tab}');
            expect(document.activeElement?.getAttribute('href')).toBe('#main');

            const field = screen.getByLabelText(new RegExp(phone));
            await userEvent.click(field);
            expect(document.activeElement).toBe(field);

            await userEvent.keyboard('{Tab}');
            expect(document.activeElement).toBe(
                screen.getByRole('button', { name: send }),
            );
            await userEvent.keyboard('{Tab}');
            expect(document.activeElement).toBe(
                screen.getByRole('link', { name: forgot }),
            );
            await userEvent.keyboard('{Shift>}{Tab}{/Shift}');
            expect(document.activeElement).toBe(
                screen.getByRole('button', { name: send }),
            );

            // Enter on an empty number says what is wrong at the field and sends nothing.
            await userEvent.click(field);
            await userEvent.keyboard('{Enter}');
            expect(field).toHaveAttribute('aria-invalid', 'true');
            expect(post).not.toHaveBeenCalled();
        },
    );
});
