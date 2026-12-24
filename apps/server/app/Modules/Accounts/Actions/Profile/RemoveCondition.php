<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Profile;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Removes a condition a person or their family wrote; never a row of the clinical record (plan-WP-08 decision 9). */
final class RemoveCondition
{
    public function __construct(private readonly PersonAccess $access, private readonly AuditLogger $audit) {}

    public function handle(User $actor, string $personId, string $id): void
    {
        $this->access->authorize($actor, $personId, Scope::Manage);

        DB::transaction(function () use ($personId, $id): void {
            $row = PersonCondition::query()->where('person_id', $personId)->whereKey($id)->lockForUpdate()->first() ?? throw new NotFoundHttpException;
            if (! $row->isFromPatient()) {
                throw new AccountsProblem('record_read_only', 409);
            }
            $this->audit->audit('condition.removed', $row, before: $row->only(['text_enc', 'onset_on', 'status']));
            $row->delete();
        }, 2);
    }
}
