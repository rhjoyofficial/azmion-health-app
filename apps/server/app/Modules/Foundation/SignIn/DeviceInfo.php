<?php

declare(strict_types=1);

namespace App\Modules\Foundation\SignIn;

use Illuminate\Http\Request;

/**
 * What a sign-in knows about the device (plan-WP-07 decisions 21 and 22): the app and platform, a name from the user
 * agent FAMILY only, the IP, the hashed install id (`X-Device-Id`: never a proof, only for limits and the fraud scan)
 * and the presented trust tokens, the only proof of a known device: on the web the HttpOnly cookie per account kind
 * (`dorodi_device_patient`, `_doctor`, `_staff`, `_partner`), in an app its `trust_token` body field. A token is never
 * logged or stored; only its SHA-256 is compared.
 */
final readonly class DeviceInfo
{
    /** @param array<string, string> $trustTokens account kind => token (web), or '*' => token (an app) */
    public function __construct(
        public string $app,
        public string $platform,
        public string $name,
        public ?string $ip,
        public ?string $fingerprintHash,
        private array $trustTokens = [],
    ) {}

    public static function fromRequest(Request $request, Surface $surface): self
    {
        $install = $request->header('X-Device-Id');
        $asked = $request->input('platform');
        $platform = $surface->isWeb() ? 'web' : (in_array($asked, ['android', 'ios'], true) ? $asked : 'android');

        $tokens = [];
        if ($surface->isWeb()) {
            foreach (['patient', 'doctor', 'staff', 'partner'] as $kind) {
                $cookie = $request->cookie(Surface::trustCookie($kind));
                if (is_string($cookie) && $cookie !== '') {
                    $tokens[$kind] = $cookie;
                }
            }
        } else {
            $token = $request->input('trust_token');
            if (is_string($token) && $token !== '') {
                $tokens['*'] = $token;
            }
        }

        return new self(
            app: $surface->app(),
            platform: $platform,
            name: $surface->isWeb() ? self::browserName((string) $request->userAgent()) : 'Dorodi app on '.($platform === 'ios' ? 'iOS' : 'Android'),
            ip: $request->ip(),
            fingerprintHash: is_string($install) && $install !== '' ? hash('sha256', $install, true) : null,
            trustTokens: $tokens,
        );
    }

    /** SHA-256 of the trust token presented for this account kind, when it has the issued format (43 base64url characters). */
    public function trustTokenHash(string $accountKind): ?string
    {
        $token = $this->trustTokens[$accountKind] ?? $this->trustTokens['*'] ?? null;
        if (! is_string($token) || preg_match('/^[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            return null;
        }

        return hash('sha256', $token, true);
    }

    /** "Chrome on Windows": the browser and system families only, never the full user agent. */
    public static function browserName(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $system = match (true) {
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone'), str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $system === null ? $browser : "{$browser} on {$system}";
    }
}
