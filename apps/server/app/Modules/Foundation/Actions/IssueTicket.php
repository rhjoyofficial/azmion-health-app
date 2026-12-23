<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Foundation\Models\AuthTicket;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\IssuedTicket;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Issue the ticket that carries a sign-in between two steps (plan-WP-07 decision 9, R12, R13): 32 random bytes as
 * base64url, stored only as the SHA-256 of that text, bound to its kind, surface, account kind, phone hash and user.
 * Life per kind: TicketKind. renew() extends a multi-step flow after each finished step, up to its cap.
 */
final class IssueTicket
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $phoneHash  raw 32-byte blind index of the phone the ticket was earned with
     * @param  array<string, mixed>  $state  step state the API has no session for (encrypted at rest)
     */
    public function handle(TicketKind $kind, Surface $surface, string $phoneHash, string $accountKind, ?string $userId,
        ?string $deviceSessionId = null, array $state = []): IssuedTicket
    {
        if ($kind->needsUser() !== ($userId !== null)) {
            throw new LogicException("a {$kind->value} ticket ".($kind->needsUser() ? 'belongs to one login' : 'comes before any login'));
        }

        $ticket = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = $this->clock->now();

        $model = AuthTicket::query()->create([
            'ticket_hash' => hash('sha256', $ticket, true),
            'kind' => $kind->value,
            'phone_hash' => $phoneHash,
            'user_id' => $userId,
            'account_kind' => $accountKind,
            'surface' => $surface->value,
            'device_session_id' => $deviceSessionId,
            'state_enc' => $state === [] ? null : $state,
            'attempts' => 0,
            'expires_at' => $this->firstExpiry($kind, $now),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return new IssuedTicket($ticket, $model);
    }

    /**
     * A step of a multi-step flow finished (R13): the ticket now lives `auth.ticket_minutes` from now, never past
     * `auth.ticket_max_minutes` from its start. False when the ticket is spent or already expired (start again).
     */
    public function renew(AuthTicket $ticket): bool
    {
        $kind = TicketKind::from((string) $ticket->getAttribute('kind'));
        if (! $kind->renewable()) {
            throw new LogicException("a {$kind->value} ticket is never renewed");
        }

        $now = $this->clock->now();
        $created = $ticket->getAttribute('created_at');
        if (! $created instanceof CarbonInterface) {
            throw new LogicException('an auth ticket always has its start time');
        }
        $created = CarbonImmutable::instance($created);
        $until = $now->addMinutes($this->settings->int('auth.ticket_minutes'));
        $cap = $created->addMinutes($this->settings->int('auth.ticket_max_minutes'));
        if ($until->greaterThan($cap)) {
            $until = $cap;
        }

        $at = $now->format('Y-m-d H:i:s.uP');
        $renewed = DB::update('UPDATE auth_tickets SET expires_at = ?, updated_at = ?
            WHERE id = ? AND consumed_at IS NULL AND expires_at > ?',
            [$until->format('Y-m-d H:i:s.uP'), $at, (string) $ticket->getKey(), $at]);

        return $renewed === 1;
    }

    private function firstExpiry(TicketKind $kind, CarbonImmutable $now): CarbonImmutable
    {
        return match ($kind) {
            TicketKind::SecondStep, TicketKind::PinReset => $now->addMinutes($this->settings->int('otp.valid_minutes')),
            TicketKind::SignUp, TicketKind::PhoneChange, TicketKind::PhoneMove => $now->addMinutes(min(
                $this->settings->int('auth.ticket_minutes'),
                $this->settings->int('auth.ticket_max_minutes'),
            )),
            TicketKind::Freeze => $now->addHours(TicketKind::FREEZE_HOURS),
            TicketKind::MoveObjection => $now->addDays(TicketKind::OBJECTION_DAYS),
        };
    }
}
