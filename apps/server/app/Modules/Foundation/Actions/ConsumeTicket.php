<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Database\Casts\Bytea;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\AuthTicket;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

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
        if (! $this->unexpired($row)) {
            throw CodeProblem::ticketInvalid();
        }

        return $row;
    }

    /**
     * The ticket under its row lock, for a step that may arrive twice (ConfirmPhoneChange, verifier round 3 R3-M1): a
     * live ticket, or a SPENT one, which the caller judges under the lock (`consumed_at` tells them apart; nothing is
     * refused as `ticket_used` here). Unknown, mismatched, or expired without having been spent: 422 `ticket_invalid`,
     * as find(). Call it inside a transaction, at the ticket's place in the caller's lock order.
     *
     * @throws CodeProblem
     */
    public function lockForStep(string $ticket, TicketKind $kind, Surface $surface, ?string $phoneHash = null, ?string $userId = null): AuthTicket
    {
        $row = $this->lookup($ticket, $kind, $surface, $phoneHash, $userId, lock: true);
        if ($row->getAttribute('consumed_at') === null && ! $this->unexpired($row)) {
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
     * Spend every open ticket that acts on the account, when it is locked (a staff lock or the owner's freeze link; B-N9
     * ended a phone move still open, the round 5 follow-up every other kind too: a forgot-PIN ticket won before the
     * lock still reset the PIN after it). A spent ticket answers 409 ticket_used, also after an unlock. Called under
     * the account's row lock. Returns how many were open.
     *
     * @param  bool  $freezeToo  also the freeze links: when a number comes back, the one a thief's number got must not
     *                           lock the owner out again (plan-WP-08 decision 37)
     */
    public function voidAll(string $userId, bool $freezeToo = false): int
    {
        $at = $this->clock->now()->format('Y-m-d H:i:s.uP');

        // Every kind that acts on the account (pin_reset, second_step, phone_change; sign_up has no account yet), never
        // the freeze link: it is bound to the replaced number and must keep working after a lock (round 5 follow-up).
        return DB::update('UPDATE auth_tickets SET consumed_at = ?, updated_at = ? WHERE user_id = ? AND (? OR kind <> ?) AND consumed_at IS NULL',
            [$at, $at, $userId, $freezeToo ? 'true' : 'false', TicketKind::Freeze->value]);
    }

    /**
     * Does the account still hold the number this ticket was won with (verifier round 5, R5-L2)? A ticket of an account
     * is issued for the phone a code proved (`phone_hash`). After a phone move the account holds another number, and a
     * ticket won on the old one acts on the account no more: the step refuses it with ticket_invalid before it writes
     * or spends anything. A step that writes asks this under the account's lock (SecondStepLock::lockUser), with the
     * account read under that lock. Never for the freeze link: it is bound to the REPLACED number on purpose.
     */
    public function numberStillHeld(AuthTicket $row, User $account): bool
    {
        if ($row->getAttribute('kind') === TicketKind::Freeze->value) {
            throw new LogicException('numberStillHeld: the freeze link is bound to the replaced number');
        }
        $issuedFor = $row->getAttribute('phone_hash');

        return is_string($issuedFor) && is_string($account->phone_hash) && hash_equals($account->phone_hash, $issuedFor);
    }

    /** @return array{0: string, 1: list<string>} */
    public static function consumeStatement(string $ticketId, CarbonImmutable $now): array
    {
        $at = $now->format('Y-m-d H:i:s.uP');

        return ['UPDATE auth_tickets SET consumed_at = ?, updated_at = ?
            WHERE id = ? AND consumed_at IS NULL AND expires_at > ?
            RETURNING id', [$at, $at, $ticketId, $at]];
    }

    private function unexpired(AuthTicket $row): bool
    {
        $expires = $row->getAttribute('expires_at');

        return $expires instanceof CarbonInterface && $expires->greaterThan($this->clock->now());
    }

    private function lookup(string $ticket, TicketKind $kind, Surface $surface, ?string $phoneHash, ?string $userId, bool $lock = false): AuthTicket
    {
        // A real ticket is 43 base64url characters; anything else is refused without a query.
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $ticket) !== 1) {
            throw CodeProblem::ticketInvalid();
        }

        $query = AuthTicket::query()->where('ticket_hash', Bytea::literal(hash('sha256', $ticket, true)));
        $row = ($lock ? $query->lockForUpdate() : $query)->first();

        $stored = $row?->getAttribute('phone_hash');
        $bound = $row instanceof AuthTicket
            && $row->getAttribute('kind') === $kind->value
            && $row->getAttribute('surface') === $surface->value
            && ($phoneHash === null || (is_string($stored) && hash_equals($stored, $phoneHash)))
            && ($userId === null || $row->getAttribute('user_id') === $userId);

        return $bound ? $row : throw CodeProblem::ticketInvalid();
    }
}
