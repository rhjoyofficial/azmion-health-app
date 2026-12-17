/**
 * The signed-in user as the server shares it on every page: exactly the five allow-listed columns
 * of App\Core\Ui\SharedUiProps::user() (plan-WP-06 R2). Nothing else reaches the browser.
 */
export type User = {
    id: string;
    /** Null for a patient who signed up with a phone only (migration 2026_12_12_000100). */
    name: string | null;
    email: string | null;
    email_verified_at: string | null;
    account_kind: string;
};

export type Auth = {
    user: User | null;
    /** Filled from WP-07; empty until then. */
    permissions: string[];
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};
