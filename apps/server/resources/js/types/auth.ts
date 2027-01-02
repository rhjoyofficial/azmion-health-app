/**
 * The signed-in user as the server shares it on every page: exactly the keys of
 * App\Core\Ui\SharedUiProps::user() (plan-WP-07 decision 34, R9). Nothing else reaches the browser.
 */
export type User = {
    id: string;
    /** The person's display name, or the masked phone (`*******678`) while none exists. */
    name: string;
    account_kind: 'patient' | 'doctor' | 'partner' | 'staff';
    /** Codes of the active roles (PAT, DOC, OPS, ...). */
    roles: string[];
    /** The role a staff user works as (AD-03); null until chosen. Never widens permissions. */
    active_role: string | null;
};

export type Auth = {
    user: User | null;
    /** Permission keys of the user's active roles (display only; the server authorises). */
    permissions: string[];
};

/**
 * The shared `sessionTimeout` prop of a signed-in web page (plan-WP-07 decision 27): the server's idle
 * limit for the timeout dialog; null for a guest. Same shape as SessionTimeoutProps in auth-pages.d.ts.
 */
export type SessionTimeout = {
    idleMinutes: number;
    warnBeforeSeconds: number;
    keepaliveUrl: string;
    signOutUrl: string;
} | null;

/**
 * The shared `stepUp` prop of a signed-in admin page (plan-WP-09 step 4, lead change L-1): where the
 * step-up dialog posts, which second step it asks for, and how long a step-up stays fresh
 * (`sessions.step_up_minutes`); null off the signed-in admin surface.
 */
export type SharedStepUp = {
    url: string;
    method: 'pin' | 'totp';
    minutes: number;
} | null;

/**
 * The shared `problem` prop of a signed-in admin page (L-1): the auth problem a failed step-up
 * flashed (`auth_errors.<code>`), shown once; null otherwise. Same shape as AuthProblem in
 * auth-pages.d.ts, every field present.
 */
export type SharedAuthProblem = {
    code: string;
    minutes: number | null;
    triesLeft: number | null;
} | null;

/**
 * The shared `notices` prop (plan-WP-07 decision 14): one-time notices of the first signed-in page
 * (Inertia's own page `flash` is a different thing, R2).
 * `recoveryCodeUsed` is the number of recovery codes left after a sign-in with one, else null.
 */
export type SharedNotices = {
    recoveryCodeUsed: number | null;
};

/**
 * The shared prop `pickedPerson` (plan-WP-08 decision 2): whose records the patient website shows; null in the own
 * account, for a guest and on every other surface. It gives no access.
 */
export type SharedPickedPerson = {
    personId: string;
    name: string;
    /** POST: ends the pick (back to the viewer's own account). */
    backUrl?: string | null;
    /** The menu shows "Health records" of this person only when their vault opens for the viewer. */
    mayReadVault?: boolean;
} | null;

/**
 * The shared prop `menuCounts` of the admin pages (App\Core\Ui\MenuCounts): key of a menu item => how much work waits behind it.
 * The key is there only while something waits.
 */
export type SharedMenuCounts = Record<string, number>;

/**
 * The shared prop `unreadNotices` (App\Modules\Support\Actions\Notices\BellCount): how many notices the login has not read, 100 at most.
 * The key is there only on a signed-in page and while something is unread.
 */
export type SharedUnreadNotices = number;

/**
 * The shared prop `dutyAlerts` (App\Modules\Vault\Support\DutyAlertWord): dangerous values that nobody has taken yet, for who sits at the
 * desk of the alerts now. The key is there only while one waits; a page that asks again gets null when none does any more.
 */
export type SharedDutyAlerts = {
    waiting: number;
    /** When the newest of them came: a newer one rings at once. */
    newestAt: string;
    /** The minutes a doctor has to take one: after them it rings again. */
    againMinutes: number;
    /** This doctor talks with a patient now: the word, and no sound. */
    isInCall: boolean;
};
