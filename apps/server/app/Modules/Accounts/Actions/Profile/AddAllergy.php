<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Profile;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;

/** Adds an allergy the person or their family manager writes (plan-WP-08 decision 9). */
final class AddAllergy
{
    /** A technical limit, far over any real list: each profile read loads every row (review RW8A-SEC, L13). */
    public const int MAX_ROWS = 200;

    public function __construct(
        private readonly PersonAccess $access,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  array{substance: string, substance_generic: string|null, reaction_enc: string|null, severity: string}  $data  checked by the Form Request */
    public function handle(User $actor, string $personId, array $data): PersonAllergy
    {
        $this->access->authorize($actor, $personId, Scope::Manage);

        return DB::transaction(function () use ($actor, $personId, $data): PersonAllergy {
            // Two adds at the limit cannot both pass: the second waits for this no-op UPDATE, and at REPEATABLE READ it
            // runs again with a fresh count, which a lock without a write would not make it do (review RW8AF, F7).
            DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]);
            // Asked again once the row is held: the record may have been merged into another meanwhile (decision 38), and what
            // is written on a tombstone nobody ever reads.
            $this->access->forget();
            $this->access->authorize($actor, $personId, Scope::Manage);
            if (PersonAllergy::query()->where('person_id', $personId)->count() >= self::MAX_ROWS) {
                throw new AccountsProblem('health_list_full', 409);
            }
            $now = $this->clock->now();
            $row = PersonAllergy::query()->create([
                ...$data, 'person_id' => $personId, 'recorded_by' => $actor->id, 'source' => 'patient', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->audit('allergy.added', $row, after: $data);

            return $row;
        }, 2);
    }
}
