<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Profile;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Removes an allergy a person or their family wrote; never a row of the clinical record (plan-WP-08 decision 9). */
final class RemoveAllergy
{
    public function __construct(private readonly PersonAccess $access, private readonly AuditLogger $audit) {}

    public function handle(User $actor, string $personId, string $id): void
    {
        $this->access->authorize($actor, $personId, Scope::Manage);

        DB::transaction(function () use ($personId, $id): void {
            $row = PersonAllergy::query()->where('person_id', $personId)->whereKey($id)->lockForUpdate()->first() ?? throw new NotFoundHttpException;
            if ($row->source !== 'patient') {
                throw new AccountsProblem('record_read_only', 409);
            }
            $this->audit->audit('allergy.removed', $row, before: $row->only(['substance', 'substance_generic', 'reaction_enc', 'severity']));
            $row->delete();
        }, 2);
    }
}
