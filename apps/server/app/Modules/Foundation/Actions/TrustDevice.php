<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Database\Casts\Bytea;
use App\Core\Time\Clock;
use App\Modules\Foundation\Models\DeviceSession;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Makes a device known after a full sign-in (plan-WP-07 decision 21): a new trust token of 32 random bytes
 * (base64url, 43 characters), only its SHA-256 stored in `device_sessions.trust_token_hash`, `trusted_at` set. The
 * token is rotated on every finished sign-in, so a copied cookie stops working at the owner's next sign-in. Returns the
 * plain token ONCE: the web puts it in the HttpOnly cookie of the account kind, the app in its secure storage.
 */
final class TrustDevice
{
    public function __construct(
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(DeviceSession $session): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = $this->clock->now();

        DB::transaction(function () use ($session, $token, $now): void {
            $updated = DB::update('UPDATE device_sessions SET trust_token_hash = ?, trusted_at = coalesce(trusted_at, ?), updated_at = ?
                WHERE id = ? AND revoked_at IS NULL', [
                Bytea::literal(hash('sha256', $token, true)),
                $now->format('Y-m-d H:i:s.uP'), $now->format('Y-m-d H:i:s.uP'), (string) $session->getKey(),
            ]);
            if ($updated !== 1) {
                throw new LogicException('TrustDevice: the device session is revoked');
            }
            $this->audit->audit('device_session.trusted', $session, after: ['trust_token_hash' => AuditLogger::CHANGED]);
        });
        $session->refresh();

        return $token;
    }
}
