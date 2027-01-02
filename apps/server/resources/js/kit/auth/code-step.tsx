// The shared sign-in screens of the three surfaces (plan-WP-07 decisions 7, 10, 24, R1, R6, R24;
// spec/06 WB-14, WB-16, DC-01, AD-01): the frame of an unauthenticated page, the phone step, the
// 6-digit code step, the second step (PIN, or authenticator code with recovery codes) and the
// set-PIN gate. The patient, console and admin pages differ only by surface words and frame.
// Every URL arrives in the page props (types/auth-pages.d.ts); nothing here builds a URL, and no
// code, PIN or ticket ever goes into a URL: each step POSTs its form to the URL it was given.
import type {
    Errors,
    Page,
    RequestPayload,
    VisitOptions,
} from '@inertiajs/core';
import { Link, router, usePage } from '@inertiajs/react';
import { Check, Info, LockKeyhole, ShieldCheck } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useCallback, useEffect, useId, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { wrapButton } from '@/kit/actions/wrap-button';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { EmergencyLine } from '@/kit/feedback/emergency';
import { IconBadge } from '@/kit/feedback/overlay-parts';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FormField } from '@/kit/forms/form-field';
import { OtpInput, PinInput } from '@/kit/forms/otp-input';
import { PhoneInput } from '@/kit/forms/phone-input';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import type { Translate } from '@/kit/i18n/i18n';
import { LayoutBanners } from '@/kit/layouts/slots';
import { WebsiteLayout } from '@/kit/layouts/website-layout';
import { SkipLink } from '@/kit/navigation/bars';
import { BrandLogo } from '@/kit/navigation/brand-logo';
import { LanguageToggle } from '@/kit/navigation/preferences';
import { SignInPhotoPanel } from './sign-in-photo-panel';
import { useNextPage } from '@/lib/next-page';
import { cn } from '@/lib/utils';
import type {
    AuthProblem,
    AuthSurface,
    SecondStepPageProps,
    SetPinPageProps,
    SignInPageProps,
} from '@/types/auth-pages';

export const CODE_LENGTH = 6;
export const PIN_LENGTH = 6;

/** Field name => message, as Inertia's `errors` gives them. */
export type FieldErrors = Record<string, string | undefined>;

/** The server's field errors of the last visit (`errors` page prop). */
export function usePageErrors(): FieldErrors {
    const { props } = usePage();

    return (props.errors ?? {}) as FieldErrors;
}

/** The `problem` of a page that came back from a visit, if any. */
export function problemOf(page: Page): AuthProblem | null {
    const props = page.props as {
        problem?: AuthProblem | null;
        /** The item page of the vault: everything of the own side stands in one group. */
        own?: { problem?: AuthProblem | null };
    };

    return props.problem ?? props.own?.problem ?? null;
}

/** `inDialog`: the answer to the second step. Set in the browser by `keepInDialog`, never by the server. */
type AnsweredProblem = AuthProblem & { inDialog?: boolean };

/**
 * Marks the problem of a page as the answer to the step-up dialog, before Inertia shows the page (`onBeforeUpdate`): the dialog says
 * it, and the page behind says nothing and keeps its place. The mark stays with the page, also after Cancel and in the history.
 */
export function keepInDialog(page: Page): void {
    const props = page.props as {
        problem?: AnsweredProblem | null;
        own?: { problem?: AnsweredProblem | null };
    };

    if (props.problem) {
        props.problem = { ...props.problem, inDialog: true };
    }

    if (props.own?.problem) {
        props.own = {
            ...props.own,
            problem: { ...props.own.problem, inDialog: true },
        };
    }
}

/** The problem that a page shows itself: a request for the second step, and the answer to it, belong to the dialog. */
export function problemOfPage(
    problem: AnsweredProblem | null | undefined,
): AuthProblem | null {
    return !problem || problem.code === 'step_up_required' || problem.inDialog
        ? null
        : problem;
}

/** The first message of a visit's errors for one of the given fields. */
export function firstError(
    errors: Errors,
    fields: string[],
): string | undefined {
    for (const field of fields) {
        const value = errors[field];

        if (typeof value === 'string' && value !== '') {
            return value;
        }
    }

    return undefined;
}

/**
 * POSTs a form to a URL from the props and keeps the busy flag and a submit counter (the error
 * summary takes focus again on each submit). Another page opens at its top (lib/next-page.ts).
 */
export function useAuthSubmit() {
    const nextPage = useNextPage();
    const [busy, setBusy] = useState(false);
    const [submits, setSubmits] = useState(0);

    const submit = useCallback(
        (
            url: string,
            data: Record<string, unknown> = {},
            options: VisitOptions = {},
        ) => {
            setSubmits((count) => count + 1);
            router.post(
                url,
                data as RequestPayload,
                nextPage({
                    ...options,
                    onStart: (visit) => {
                        setBusy(true);
                        options.onStart?.(visit);
                    },
                    onFinish: (visit) => {
                        setBusy(false);
                        options.onFinish?.(visit);
                    },
                }),
            );
        },
        [nextPage],
    );

    return { busy, submit, submits };
}

/**
 * The words of one server problem code (`auth_errors.<code>`). The tries left show only on the
 * patient surface (R3); a lock without known minutes says "try again later"; an unknown code gets
 * the general sentence instead of its key.
 */
export function problemText(
    t: Translate,
    problem: AuthProblem,
    {
        showTries = false,
        values = {},
    }: { showTries?: boolean; values?: Record<string, string | number> } = {},
): string {
    const { code, minutes, triesLeft } = problem;

    if (code === 'code_invalid' && showTries && typeof triesLeft === 'number') {
        return t('auth.code_wrong_tries', { n: triesLeft });
    }

    if (
        (code === 'pin_locked' || code === 'too_many_attempts') &&
        (minutes === null || minutes === undefined)
    ) {
        return t('auth.problem.locked_later');
    }

    // A day's wait reads "24 hours", not "1440 minutes"; AuthProblem::title() has the same rule.
    if (
        code === 'cooloff_active' &&
        typeof minutes === 'number' &&
        minutes > 120
    ) {
        return t('auth_errors.cooloff_active_hours', {
            h: Math.ceil(minutes / 60),
        });
    }

    const key = `auth_errors.${code}`;
    const text = t(key, { m: minutes ?? '', ...values });

    return text === key ? t('auth.problem.generic') : text;
}

/** The page's problem as a red alert that is read out when it appears. */
export function ProblemAlert({
    problem,
    surface,
    values,
    className,
}: {
    problem: AuthProblem | null;
    surface: AuthSurface;
    values?: Record<string, string | number>;
    className?: string;
}) {
    const { t } = useI18n();

    if (!problem) {
        return null;
    }

    return (
        <Alert
            tone="danger"
            announce
            title={problemText(t, problem, {
                showTries: surface === 'patient_web',
                values,
            })}
            className={className}
        />
    );
}

const areaKey: Record<AuthSurface, string> = {
    patient_web: 'nav.area.patient',
    console: 'nav.area.console',
    admin: 'nav.area.admin',
};

/** The surface's name (My health, Doctor console, Admin panel). */
export function useAreaName(surface: AuthSurface): string {
    const { t } = useI18n();

    return t(areaKey[surface]);
}

function AuthCard({
    title,
    description,
    icon,
    children,
}: {
    title: string;
    description?: ReactNode;
    /** The round icon above the title (WB-16 lock, DC-01 / AD-01 shield). */
    icon?: LucideIcon;
    children: ReactNode;
}) {
    const titleId = useId();

    return (
        <section
            aria-labelledby={titleId}
            className="flex w-full flex-col gap-5 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4"
        >
            <div className="flex flex-col gap-2">
                {icon ? <IconBadge icon={icon} tone="confirm" /> : null}
                <h1 id={titleId} className="text-h1 text-text-primary">
                    {title}
                </h1>
                {description ? (
                    <div className="text-body text-text-secondary">
                        {description}
                    </div>
                ) : null}
            </div>
            {children}
        </section>
    );
}

/**
 * The frame of a page before sign-in: the patient pages sit in the public website (WB-14), the
 * console and admin pages on a quiet centred card with the brand, the area name and the
 * language switch (DC-01, AD-01). One h1 (the card title), the skip link, <main id="main">.
 */
export function AuthFrame({
    surface,
    title,
    description,
    icon,
    photo = false,
    children,
}: {
    surface: AuthSurface;
    title: string;
    description?: ReactNode;
    icon?: LucideIcon;
    /**
     * The photo panel beside the card from 1024 px (owner decision 14 Dec 2026, WB-14, DC-01,
     * AD-01). It follows the card in the page, so a screen reader reads the form first.
     */
    photo?: boolean;
    children: ReactNode;
}) {
    const { t } = useI18n();
    const panel = photo ? (
        <SignInPhotoPanel surface={surface} className="lg:order-first" />
    ) : null;
    const card = (
        <AuthCard title={title} description={description} icon={icon}>
            {children}
            {surface === 'patient_web' ? null : (
                // DC-01 / AD-01: staff and doctors are told every sign-in is written down.
                <p className="text-caption-regular text-text-secondary">
                    {t('auth.every_sign_in_logged')}
                </p>
            )}
        </AuthCard>
    );

    if (surface === 'patient_web') {
        return (
            <WebsiteLayout>
                {/* The split is as tall as WB-14's content (836 px), not the viewport: a
                    viewport height would grow with a full-page shot and stretch the photo. */}
                <div
                    className={cn(
                        photo && 'lg:grid lg:min-h-[52.25rem] lg:grid-cols-2',
                    )}
                >
                    <div className="mx-auto flex w-full max-w-md px-4 py-10 max-sm:py-6 lg:items-center">
                        {card}
                    </div>
                    {panel}
                </div>
            </WebsiteLayout>
        );
    }

    return (
        <div className="flex min-h-svh flex-col bg-surface-page">
            <SkipLink />
            <header className="border-b border-border-default bg-surface-card">
                <div
                    className={cn(
                        'mx-auto flex max-w-md flex-wrap items-center gap-3 px-4 py-3',
                        photo && 'lg:max-w-none lg:px-10',
                    )}
                >
                    {/* AD-01: from 1024 px the dark photo panel carries the logo, so the top bar
                        does not repeat it (the language switch stays). */}
                    <BrandLogo
                        size="sm"
                        className={cn(
                            photo && surface === 'admin' && 'lg:hidden',
                        )}
                    />
                    <span className="text-caption-regular text-text-secondary">
                        {t(areaKey[surface])}
                    </span>
                    <LanguageToggle className="ml-auto" />
                </div>
            </header>
            <LayoutBanners />
            {photo ? (
                <main
                    id="main"
                    tabIndex={-1}
                    className="flex w-full flex-1 flex-col outline-none lg:grid lg:grid-cols-2"
                >
                    <div className="mx-auto flex w-full max-w-md flex-col px-4 py-10 max-sm:py-6 lg:justify-center">
                        {card}
                    </div>
                    {panel}
                </main>
            ) : (
                <main
                    id="main"
                    tabIndex={-1}
                    className="mx-auto flex w-full max-w-md flex-1 flex-col px-4 py-10 outline-none max-sm:py-6"
                >
                    {card}
                </main>
            )}
        </div>
    );
}

/** WB-14 / DC-01 / AD-01 step 1: the phone number (E.164 from the kit's PhoneInput). */
export function PhoneStep({
    error,
    busy,
    submitLabel,
    onSubmit,
}: {
    error?: string;
    busy: boolean;
    submitLabel?: string;
    onSubmit: (phone: string) => void;
}) {
    const { t } = useI18n();
    const [phone, setPhone] = useState<FieldResult<string>>({
        value: null,
        text: '',
    });
    const [clientError, setClientError] = useState<string>();

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (phone.value === null) {
            setClientError(phone.error ?? t('auth_errors.phone_invalid'));

            return;
        }

        setClientError(undefined);
        onSubmit(phone.value);
    };

    return (
        <form noValidate onSubmit={submit} className="flex flex-col gap-4">
            <FormField
                id="phone"
                label={t('auth.phone_number')}
                hint={t('auth.phone_hint')}
                error={clientError ?? error}
                required
            >
                {(control) => (
                    <PhoneInput
                        {...control}
                        onValueChange={(result) => {
                            setPhone(result);
                            setClientError(undefined);
                        }}
                    />
                )}
            </FormField>
            <Button type="submit" block loading={busy}>
                {submitLabel ?? t('auth.send_code')}
            </Button>
        </form>
    );
}

/** Seconds counting down to 0 from `seconds`; `restart()` starts again from `seconds`. */
export function useCountdown(seconds: number) {
    const [left, setLeft] = useState(seconds);
    const [from, setFrom] = useState(seconds);

    // A new value from the server starts the count again (adjusting state during render).
    if (seconds !== from) {
        setFrom(seconds);
        setLeft(seconds);
    }

    useEffect(() => {
        if (left <= 0) {
            return;
        }

        const id = setTimeout(() => setLeft((value) => value - 1), 1000);

        return () => clearTimeout(id);
    }, [left]);

    return { left, restart: () => setLeft(seconds) };
}

/**
 * The polite live region that says a code was sent (always in the page, so a screen reader hears
 * it change). Enumeration-safe words (decision 7) and the masked number only.
 */
export function CodeSentStatus({
    phoneMasked,
}: {
    phoneMasked: string | null;
}) {
    const { t } = useI18n();

    return (
        <p
            role="status"
            aria-live="polite"
            className={cn(
                'text-body text-text-secondary',
                phoneMasked === null && 'sr-only',
            )}
        >
            {phoneMasked === null ? null : (
                <>
                    {t('auth.code_sent')}:{' '}
                    <span
                        dir="ltr"
                        className="text-body-strong text-text-primary"
                    >
                        {phoneMasked}
                    </span>
                </>
            )}
        </p>
    );
}

/** Testing only (AD-61): the code is on the message log of a developer PC. */
export function DevMessagesHint({ url }: { url: string | null }) {
    const { t } = useI18n();

    if (url === null) {
        return null;
    }

    return (
        <Alert tone="info" title={t('auth.dev_code_hint')}>
            <a
                href={url}
                target="_blank"
                rel="noreferrer"
                className="text-body-strong text-text-link underline"
            >
                {t('auth.open_message_log')}
                <span className="sr-only"> ({t('auth.new_tab')})</span>
            </a>
        </Alert>
    );
}

/** The 6-digit code step (PA-04 / WB-14): boxes, resend after the timer, change number. */
export function CodeStep({
    codeLength = CODE_LENGTH,
    resendAfterSeconds,
    codeValidMinutes,
    manyAsk = false,
    error,
    busy,
    onVerify,
    onResend,
    onChangeNumber,
}: {
    codeLength?: number;
    resendAfterSeconds: number;
    codeValidMinutes?: number;
    /** The server says so of the whole day, never of this number. */
    manyAsk?: boolean;
    error?: string;
    busy: boolean;
    onVerify: (code: string) => void;
    onResend: () => void;
    /** Back to the phone step; without it the button is not shown. */
    onChangeNumber?: () => void;
}) {
    const { t } = useI18n();
    const [code, setCode] = useState('');
    const [clientError, setClientError] = useState<string>();
    const countdown = useCountdown(resendAfterSeconds);

    const verify = (value: string) => {
        if (value.length !== codeLength) {
            setClientError(t('auth.code_format'));

            return;
        }

        setClientError(undefined);
        onVerify(value);
    };

    return (
        <div className="flex flex-col gap-4">
            {manyAsk ? (
                <Alert tone="info" title={t('auth.many_ask_for_codes')} />
            ) : null}
            <form
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    verify(code);
                }}
                className="flex flex-col gap-4"
            >
                <FormField
                    id="code"
                    label={t('auth.enter_code')}
                    hint={
                        codeValidMinutes
                            ? t('auth.code_valid_for', { m: codeValidMinutes })
                            : undefined
                    }
                    error={clientError ?? error}
                    required
                >
                    {(control) => (
                        <OtpInput
                            {...control}
                            length={codeLength}
                            value={code}
                            onChange={(value) => {
                                setCode(value);
                                setClientError(undefined);
                            }}
                            onComplete={(value) => {
                                if (!busy) {
                                    verify(value);
                                }
                            }}
                        />
                    )}
                </FormField>
                {/* WB-14 / DC-01 / AD-01: a code is verified. */}
                <Button type="submit" block loading={busy}>
                    {t('auth.verify')}
                </Button>
            </form>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Button
                    variant="ghost"
                    size="sm"
                    className={wrapButton}
                    disabled={countdown.left > 0 || busy}
                    onClick={() => {
                        countdown.restart();
                        onResend();
                    }}
                >
                    {countdown.left > 0
                        ? t('auth.resend_in', { s: countdown.left })
                        : t('auth.resend_code')}
                </Button>
                {onChangeNumber ? (
                    <Button
                        variant="ghost"
                        size="sm"
                        disabled={busy}
                        onClick={onChangeNumber}
                    >
                        {t('auth.change_number')}
                    </Button>
                ) : null}
            </div>
        </div>
    );
}

const noticeKey = {
    signed_out: 'auth.signed_out',
    signed_out_idle: 'auth.notice.signed_out_idle',
    signed_out_unsaved: 'auth.notice.signed_out_unsaved',
    signed_out_other_surface: 'auth.notice.signed_out_other_surface',
    freeze_done: 'auth.notice.freeze_done',
} as const;

/** A way out beside a form, easy to hit and never louder than the form; nothing where the server names none. */
export function QuietWay({
    href,
    label,
}: {
    href: string | null | undefined;
    label: string;
}) {
    return href ? (
        <Link
            href={href}
            className="inline-flex min-h-touch items-center text-body-strong text-text-link underline"
        >
            {label}
        </Link>
    ) : null;
}

/** WB-14 / DC-01 / AD-01: phone, then code, then (admin, R24) the account to sign in to. */
export function SignInScreen(props: SignInPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, submit, submits } = useAuthSubmit();
    const [kind, setKind] = useState<'staff' | 'partner' | undefined>(
        props.accounts?.[0]?.kind,
    );
    const { surface, step, actions } = props;
    const patient = surface === 'patient_web';

    const title =
        step === 'choose_account'
            ? t('auth.choose_account.title')
            : patient
              ? t('auth.title.patient_sign_in')
              : surface === 'console'
                ? t('auth.title.console_sign_in')
                : t('auth.title.admin_sign_in');
    const description =
        step === 'phone'
            ? patient
                ? t('auth.intro.patient')
                : t('auth.intro.staff')
            : step === 'choose_account'
              ? t('auth.choose_account.body')
              : undefined;
    // WB-14 / DC-01 / AD-01: a wrong code is shown at the boxes (red, words under them); the alert
    // stays for screen readers only, so the words are still read out when the page comes back.
    const codeProblem =
        step === 'code' && props.problem?.code === 'code_invalid'
            ? problemText(t, props.problem, { showTries: patient })
            : undefined;

    return (
        <AuthFrame
            surface={surface}
            title={title}
            description={description}
            photo
        >
            {/* Somebody who ticked a danger sign after their session had ended lands here (BR-10). */}
            {patient ? <EmergencyLine /> : null}
            {props.notice ? (
                <Alert
                    tone={props.notice === 'freeze_done' ? 'success' : 'info'}
                    announce
                    title={t(noticeKey[props.notice])}
                />
            ) : null}
            <ProblemAlert
                problem={props.problem}
                surface={surface}
                className={codeProblem ? 'sr-only' : undefined}
            />
            <ErrorSummary
                errors={errors}
                focusKey={submits}
                fieldIds={{ kind: 'account-kind' }}
            />
            <CodeSentStatus
                phoneMasked={step === 'code' ? props.phoneMasked : null}
            />
            {step === 'phone' ? (
                <PhoneStep
                    error={errors.phone}
                    busy={busy}
                    onSubmit={(phone) => submit(actions.sendCode, { phone })}
                />
            ) : null}
            {step === 'code' ? (
                <>
                    <CodeStep
                        codeLength={props.codeLength}
                        resendAfterSeconds={props.resendAfterSeconds}
                        codeValidMinutes={props.codeValidMinutes}
                        manyAsk={props.manyAskForCodes}
                        error={errors.code ?? codeProblem}
                        busy={busy}
                        onVerify={(code) =>
                            submit(actions.verifyCode, { code })
                        }
                        // The server keeps the number of this sign-in in the session.
                        onResend={() =>
                            submit(actions.sendCode, { resend: true })
                        }
                        onChangeNumber={() => submit(actions.changeNumber)}
                    />
                    <DevMessagesHint url={props.devMessagesUrl} />
                </>
            ) : null}
            {step === 'choose_account' && actions.chooseAccount ? (
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (kind && actions.chooseAccount) {
                            submit(actions.chooseAccount, { kind });
                        }
                    }}
                >
                    <RadioGroup
                        label={t('auth.choose_account.label')}
                        error={errors.kind}
                        required
                        value={kind}
                        onChange={setKind}
                        options={(props.accounts ?? []).map((account) => ({
                            value: account.kind,
                            label: account.label,
                            hint:
                                account.kind === 'staff'
                                    ? t('auth.account_kind.staff')
                                    : t('auth.account_kind.partner'),
                        }))}
                    />
                    <Button type="submit" block loading={busy} disabled={!kind}>
                        {t('auth.continue')}
                    </Button>
                </form>
            ) : null}
            {patient && step !== 'choose_account' ? (
                <div className="flex flex-col items-start">
                    {step === 'phone' ? (
                        <QuietWay
                            href={actions.forgotPin}
                            label={t('auth.forgot_pin')}
                        />
                    ) : null}
                    {/* Also where the code is waited for: it goes to a SIM that may be gone. */}
                    <QuietWay
                        href={actions.lostNumber}
                        label={t('auth.lost_number')}
                    />
                </div>
            ) : null}
        </AuthFrame>
    );
}

/** Client checks of a new PIN typed twice (the server checks again, and the "too easy" list). */
export function checkPinPair(
    t: Translate,
    pin: string,
    confirmation: string,
): FieldErrors {
    if (pin.length !== PIN_LENGTH) {
        return { pin: t('auth_errors.pin_format') };
    }

    if (confirmation !== pin) {
        return { pin_confirmation: t('auth.pin_mismatch') };
    }

    return {};
}

/**
 * A new 6-digit PIN typed twice (set PIN, sign-up, forgot PIN, change PIN). When one of the two is refused both are empty and the cursor
 * stands in the first: nobody can see in the dots which digits stood there.
 */
export function PinPairFields({
    pin,
    confirmation,
    onPinChange,
    onConfirmationChange,
    errors,
    disabled,
    label,
}: {
    pin: string;
    confirmation: string;
    onPinChange: (value: string) => void;
    onConfirmationChange: (value: string) => void;
    errors: FieldErrors;
    disabled?: boolean;
    label?: string;
}) {
    const { t } = useI18n();
    const first = useRef<HTMLInputElement>(null);
    const emptyBoth = () => {
        onPinChange('');
        onConfirmationChange('');
    };

    return (
        <>
            <FormField
                id="pin"
                label={label ?? t('auth.set_pin')}
                hint={t('auth.pin_rules')}
                error={errors.pin}
                required
                disabled={disabled}
            >
                {(control) => (
                    <PinInput
                        {...control}
                        // The cursor comes back here also when the second one is refused: its message is read with this field.
                        aria-describedby={
                            [
                                control['aria-describedby'],
                                errors.pin_confirmation &&
                                    'pin_confirmation-error',
                            ]
                                .filter(Boolean)
                                .join(' ') || undefined
                        }
                        ref={first}
                        length={PIN_LENGTH}
                        value={pin}
                        onChange={onPinChange}
                        onRefused={emptyBoth}
                    />
                )}
            </FormField>
            <FormField
                id="pin_confirmation"
                label={t('auth.pin_again')}
                error={errors.pin_confirmation}
                required
                disabled={disabled}
            >
                {(control) => (
                    <PinInput
                        {...control}
                        length={PIN_LENGTH}
                        value={confirmation}
                        onChange={onConfirmationChange}
                        onRefused={emptyBoth}
                        cursorTo={first}
                    />
                )}
            </FormField>
        </>
    );
}

/** The second-step field of the enrolled method (R6): the PIN, or the authenticator code. */
export function SecondStepField({
    method,
    value,
    onChange,
    onComplete,
    error,
    disabled,
    hint,
    id,
}: {
    method: 'pin' | 'totp';
    value: string;
    onChange: (value: string) => void;
    onComplete?: (value: string) => void;
    error?: string;
    disabled?: boolean;
    hint?: string;
    id?: string;
}) {
    const { t } = useI18n();

    return (
        <FormField
            id={id ?? (method === 'pin' ? 'pin' : 'code')}
            label={method === 'pin' ? t('auth.enter_pin') : t('auth.totp_code')}
            hint={hint}
            error={error}
            required
            disabled={disabled}
        >
            {(control) =>
                method === 'pin' ? (
                    <PinInput
                        {...control}
                        length={PIN_LENGTH}
                        value={value}
                        onChange={onChange}
                        onComplete={onComplete}
                    />
                ) : (
                    <OtpInput
                        {...control}
                        length={CODE_LENGTH}
                        value={value}
                        onChange={onChange}
                        onComplete={onComplete}
                    />
                )
            }
        </FormField>
    );
}

/**
 * WB-16 / DC-01 / AD-01 second step. A TOTP user sees no PIN field (R6); recovery codes only where
 * allowed; "Forgot PIN?" only on the patient surface, staff and doctors are told to ask an admin
 * (R1, R7). `locked` shows the lock and disables the form; `ask_admin` hides it.
 */
export function SecondStepScreen(props: SecondStepPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, submit, submits } = useAuthSubmit();
    const [value, setValue] = useState('');
    const [recovery, setRecovery] = useState(false);
    const [recoveryCode, setRecoveryCode] = useState('');
    const [clientError, setClientError] = useState<string>();
    const { surface, method, state, actions } = props;
    const patient = surface === 'patient_web';
    const locked = state === 'locked';

    const title =
        state === 'ask_admin'
            ? t('auth_errors.ask_admin')
            : method === 'pin'
              ? t('auth.enter_pin')
              : t('auth.totp_code');
    const description =
        state === 'ask_admin'
            ? t('auth.ask_admin_body')
            : method === 'totp'
              ? t('auth.second_step.totp_body')
              : patient
                ? t('auth.second_step.new_browser')
                : t('auth.second_step.staff_pin');

    const send = (typed: string) => {
        if (recovery) {
            if (recoveryCode.trim() === '') {
                setClientError(t('auth.recovery.required'));

                return;
            }

            setClientError(undefined);
            submit(actions.submit, { recovery_code: recoveryCode.trim() });

            return;
        }

        if (typed.length !== PIN_LENGTH) {
            setClientError(
                method === 'pin'
                    ? t('auth_errors.pin_format')
                    : t('auth.code_format'),
            );

            return;
        }

        setClientError(undefined);
        submit(
            actions.submit,
            method === 'pin' ? { pin: typed } : { code: typed },
        );
    };

    // WB-16 / DC-01 / AD-01: a wrong PIN or authenticator code is shown at the field (as the code
    // step); the alert stays for screen readers. A wrong recovery code keeps the visible alert:
    // the page comes back on the authenticator field.
    const secondProblem =
        props.problem &&
        !recovery &&
        (props.problem.code === 'pin_invalid' ||
            props.problem.code === 'totp_invalid')
            ? problemText(t, props.problem, { showTries: patient })
            : undefined;
    const fieldError =
        clientError ??
        (recovery
            ? errors.recovery_code
            : method === 'pin'
              ? errors.pin
              : errors.code) ??
        secondProblem;

    return (
        <AuthFrame
            surface={surface}
            title={title}
            description={description}
            icon={method === 'pin' && patient ? LockKeyhole : ShieldCheck}
            // DC-01 / AD-01 draw the second step beside the photo; WB-16 is not in the owner's list.
            photo={!patient}
        >
            {/* DC-01 / AD-01: where the person is in the sign-in. */}
            <div className="flex flex-wrap gap-2">
                <Badge tone="success" icon={Check}>
                    {t('auth.second_step.code_checked')}
                </Badge>
                <Badge tone="info" icon={Info}>
                    {t('auth.second_step.step_of', { n: 2, total: 2 })}
                </Badge>
            </div>
            <p className="text-body text-text-secondary">
                {t('auth.signing_in_as')}{' '}
                <span dir="ltr" className="text-body-strong text-text-primary">
                    {props.phoneMasked}
                </span>
            </p>
            {surface === 'admin' && state !== 'ask_admin' ? (
                // AD-01: staff and partner roles are off the may-disable list (CR-05).
                <div className="flex flex-col items-start gap-1">
                    <Badge tone="primary" icon={ShieldCheck}>
                        {t('auth.required_by_role')}
                    </Badge>
                    <p className="text-caption-regular text-text-secondary">
                        {t('auth.two_step.required_body')}
                    </p>
                </div>
            ) : null}
            {state === 'ask_admin' ? null : (
                <>
                    {locked && !props.problem ? (
                        <Alert
                            tone="danger"
                            announce
                            title={t('auth.problem.locked_later')}
                        />
                    ) : null}
                    <ProblemAlert
                        problem={props.problem}
                        surface={surface}
                        className={secondProblem ? 'sr-only' : undefined}
                    />
                    <ErrorSummary errors={errors} focusKey={submits} />
                    <form
                        noValidate
                        className="flex flex-col gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            send(value);
                        }}
                    >
                        {recovery ? (
                            <FormField
                                id="recovery_code"
                                label={t('auth.recovery.label')}
                                hint={t('auth.recovery.hint')}
                                error={fieldError}
                                required
                                disabled={locked}
                            >
                                {(control) => (
                                    <TextInput
                                        {...control}
                                        autoComplete="off"
                                        spellCheck={false}
                                        value={recoveryCode}
                                        onChange={(event) =>
                                            setRecoveryCode(event.target.value)
                                        }
                                    />
                                )}
                            </FormField>
                        ) : (
                            <SecondStepField
                                method={method}
                                value={value}
                                onChange={(next) => {
                                    setValue(next);
                                    setClientError(undefined);
                                }}
                                error={fieldError}
                                disabled={locked}
                            />
                        )}
                        {/* DC-01 / AD-01 verify a code; WB-16 continues after the PIN. */}
                        <Button
                            type="submit"
                            block
                            loading={busy}
                            disabled={locked}
                        >
                            {method === 'totp' || recovery
                                ? t('auth.verify')
                                : t('auth.continue')}
                        </Button>
                    </form>
                    {method === 'totp' && props.recoveryAllowed ? (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="self-start"
                            disabled={locked}
                            onClick={() => {
                                setRecovery((on) => !on);
                                setClientError(undefined);
                            }}
                        >
                            {recovery
                                ? t('auth.use_totp_code')
                                : t('auth.use_recovery_code')}
                        </Button>
                    ) : null}
                </>
            )}
            {patient && actions.forgotPin ? (
                <Link
                    href={actions.forgotPin}
                    className="self-start text-body-strong text-text-link underline"
                >
                    {t('auth.forgot_pin')}
                </Link>
            ) : null}
            {!patient && state !== 'ask_admin' ? (
                <p className="text-caption-regular text-text-secondary">
                    {t('auth.staff_lost_second_step')}
                </p>
            ) : null}
            <Button
                variant="secondary"
                block
                disabled={busy}
                onClick={() => submit(actions.cancel)}
            >
                {t('auth.start_again')}
            </Button>
        </AuthFrame>
    );
}

/** The set-PIN gate of a staff or doctor account without a PIN (decision 23, R7). */
export function SetPinScreen(props: SetPinPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, submit, submits } = useAuthSubmit();
    const [pin, setPin] = useState('');
    const [confirmation, setConfirmation] = useState('');
    const [clientErrors, setClientErrors] = useState<FieldErrors>({});
    const shown = { ...errors, ...clientErrors };

    return (
        <AuthFrame
            surface={props.surface}
            title={t('auth.set_pin')}
            description={t('auth.set_pin_body')}
        >
            <ProblemAlert problem={props.problem} surface={props.surface} />
            <ErrorSummary errors={shown} focusKey={submits} />
            <form
                noValidate
                className="flex flex-col gap-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    const found = checkPinPair(t, pin, confirmation);
                    setClientErrors(found);

                    if (Object.keys(found).length === 0) {
                        submit(props.actions.submit, {
                            pin,
                            pin_confirmation: confirmation,
                        });
                    }
                }}
            >
                <PinPairFields
                    pin={pin}
                    confirmation={confirmation}
                    onPinChange={setPin}
                    onConfirmationChange={setConfirmation}
                    errors={shown}
                />
                <Button type="submit" block loading={busy}>
                    {t('auth.save_pin')}
                </Button>
            </form>
            <Button
                variant="secondary"
                block
                disabled={busy}
                onClick={() => submit(props.actions.cancel)}
            >
                {t('auth.start_again')}
            </Button>
        </AuthFrame>
    );
}
