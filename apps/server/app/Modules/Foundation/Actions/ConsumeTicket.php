<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Database\Casts\Bytea;
use App\Core\Time\Clock;
use App\Modules\Foundation\Models\AuthTicket;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Read or spend a presented ticket (plan-WP-07 decision 9, R15). A ticket counts only for the kind and surface it was
 * issued for, and, when the caller names them, the phone hash and user it was earned with: a console ticket cannot
 * finish an admin sign-in. Every mismatch, an unknown, malformed or expired ticket gets the same 422 `ticket_invalid`;
 * a spent one 409 `ticket_used`. consume() spends it with one conditional UPDATE (consumeStatement, used by the race
 * test): two requests with one ticket cannot both pass. Callers that must write in the same transaction (RegisterPatient)
 * call consume() inside it.
 */
final class ConsumeTicket
{
    public function __construct(private readonly Clock $clock) {}

    /** The live ticket, NOT spent (a step of a multi-step flow). @throws CodeProblem */
    public function find(string $ticket, TicketKind $kind, Surface $surface, ?string $phoneHash = null, ?string $userId = null): AuthTicket
    {
        $row = $this->lookup($ticket, $kind, $surface, $phoneHash, $userId);
        if ($row->getAttribute('consumed_at') !== null) {
            throw CodeProblem::ticketUsed();
        }
        $expires = $row->getAttribute('expires_at');
        if (! $expires instanceof CarbonInterface || ! $expires->greaterThan($this->clock->now())) {
            throw CodeProblem::ticketInvalid();
        }

        return $row;
    }

    /** Spend the ticket once. @throws CodeProblem */
    public function consume(string $ticket, TicketKind $kind, Surface $surface, ?string $phoneHash = null, ?string $userId = null): AuthTicket
    {
        $row = $this->find($ticket, $kind, $surface, $phoneHash, $userId);
        $now = $this->clock->now();

        [$sql, $bindings] = self::consumeStatement((string) $row->getKey(), $now);
        if (DB::select($sql, $bindings) === []) {
            throw CodeProblem::ticketUsed();
        }

        $row->setAttribute('consumed_at', $now);
        $row->syncOriginalAttribute('consumed_at');

        return $row;
    }

    /**
     * Spend every open ticket of this kind an account holds (B-N9: the owner's freeze link ends a phone move still
     * open). Returns how many were open.
     */
    public function voidAll(string $userId, TicketKind $kind): int
    {
        $at = $this->clock->now()->format('Y-m-d H:i:s.uP');

        return DB::update('UPDATE auth_tickets SET consumed_at = ?, updated_at = ? WHERE user_id = ? AND kind = ? AND consumed_at IS NULL',
            [$at, $at, $userId, $kind->value]);
    }

    /** @return array{0: string, 1: list<string>} */
    public static function consumeStatement(string $ticketId, CarbonImmutable $now): array
    {
        $at = $now->format('Y-m-d H:i:s.uP');

        return ['UPDATE auth_tickets SET consumed_at = ?, updated_at = ?
            WHERE id = ? AND consumed_at IS NULL AND expires_at > ?
            RETURNING id', [$at, $at, $ticketId, $at]];
    }

    private function lookup(string $ticket, TicketKind $kind, Surface $surface, ?string $phoneHash, ?string $userId): AuthTicket
    {
        // A real ticket is 43 base64url characters; anything else is refused without a query.
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $ticket) !== 1) {
            throw CodeProblem::ticketInvalid();
        }

        $row = AuthTicket::query()->where('ticket_hash', Bytea::literal(hash('sha256', $ticket, true)))->first();

        $stored = $row?->getAttribute('phone_hash');
        $bound = $row instanceof AuthTicket
            && $row->getAttribute('kind') === $kind->value
            && $row->getAttribute('surface') === $surface->value
            && ($phoneHash === null || (is_string($stored) && hash_equals($stored, $phoneHash)))
            && ($userId === null || $row->getAttribute('user_id') === $userId);

        return $bound ? $row : throw CodeProblem::ticketInvalid();
    }
}
