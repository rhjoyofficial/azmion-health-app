<?php

declare(strict_types=1);

namespace App\Modules\Foundation\SignIn;

use App\Models\User;

/**
 * Where a sign-in stands after a step (plan-WP-07 decision 26). The plain ticket, trust token and API token are here
 * ONCE for the web session or the app's JSON body; they are never logged, stored or put in a URL.
 */
final readonly class SignInResult
{
    /**
     * @param  list<string>  $accounts  the account kinds to choose from (R24, admin surface)
     * @param  array{secret: string, qr: string}|null  $totp  an authenticator enrolment to show once (enrol gate)
     * @param  list<string>|null  $recoveryCodes  recovery codes to show once
     */
    public function __construct(
        public SignInStep $step,
        public ?User $user = null,
        public ?string $ticket = null,
        public array $accounts = [],
        public ?string $deviceSessionId = null,
        public ?string $trustToken = null,
        public ?string $apiToken = null,
        public ?string $apiTokenExpiresAt = null,
        public bool $newDevice = false,
        public ?int $recoveryCodesLeft = null,
        public ?array $totp = null,
        public ?array $recoveryCodes = null,
    ) {}

    public function signedIn(): bool
    {
        return $this->step === SignInStep::SignedIn;
    }
}
