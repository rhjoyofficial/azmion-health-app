<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Profile;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;

/** Adds a condition the person or their family manager writes (plan-WP-08 decision 9). */
final class AddCondition
{
    public function __construct(
        private readonly PersonAccess $access,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  array{text_enc: string, onset_on: string|null, status: string}  $data  checked by the Form Request */
    public function handle(User $actor, string $personId, array $data): PersonCondition
    {
        $this->access->authorize($actor, $personId, Scope::Manage);

        return DB::transaction(function () use ($actor, $personId, $data): PersonCondition {
            $now = $this->clock->now();
            $row = PersonCondition::query()->create([
                ...$data, 'person_id' => $personId, 'recorded_by' => $actor->id, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->audit('condition.added', $row, after: $data);

            return $row;
        }, 2);
    }
}
