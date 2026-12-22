<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Profile;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;

/** Adds an allergy the person or their family manager writes (plan-WP-08 decision 9). */
final class AddAllergy
{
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
            $now = $this->clock->now();
            $row = PersonAllergy::query()->create([
                ...$data, 'person_id' => $personId, 'recorded_by' => $actor->id, 'source' => 'patient', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->audit('allergy.added', $row, after: $data);

            return $row;
        }, 2);
    }
}
