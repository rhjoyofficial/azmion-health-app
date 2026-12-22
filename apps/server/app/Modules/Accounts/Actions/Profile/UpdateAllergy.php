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
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Changes an allergy a person or their family wrote (plan-WP-08 decision 9). A row of a doctor or an import is the clinical
 * record: 409 `record_read_only`. The row is found only under its person, else 404 (decision 40).
 */
final class UpdateAllergy
{
    public function __construct(
        private readonly PersonAccess $access,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  array{substance: string, substance_generic: string|null, reaction_enc: string|null, severity: string}  $data  checked by the Form Request */
    public function handle(User $actor, string $personId, string $id, array $data): void
    {
        $this->access->authorize($actor, $personId, Scope::Manage);

        DB::transaction(function () use ($personId, $id, $data): void {
            $row = PersonAllergy::query()->where('person_id', $personId)->whereKey($id)->lockForUpdate()->first() ?? throw new NotFoundHttpException;
            if ($row->source !== 'patient') {
                throw new AccountsProblem('record_read_only', 409);
            }
            $row->forceFill($data);
            $changed = array_keys($row->getDirty());
            if ($changed === []) {
                return;
            }
            $before = array_map(fn (string $field): mixed => $row->getOriginal($field), array_combine($changed, $changed));
            $row->forceFill(['updated_at' => $this->clock->now()])->save();
            $this->audit->audit('allergy.updated', $row, before: $before, after: array_intersect_key($data, $before));
        }, 2);
    }
}
