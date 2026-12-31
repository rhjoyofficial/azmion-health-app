<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Values;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\ForgetHiddenItem;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultProblem;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Takes a typed value out of every read (plan-WP-18 decision 26). The row goes later, with PurgeDeletedVaultFilesJob, because a legal hold
 * must be able to keep it. A value a doctor was shown is part of the doctor's record: it stays, and the doctor calls it a false alarm.
 */
final class DeleteObservation
{
    public function __construct(
        private readonly PersonRow $people,
        private readonly VaultAccess $access,
        private readonly ForgetHiddenItem $hidden,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(User $actor, string $personId, string $valueId): void
    {
        DB::transaction(function () use ($actor, $personId, $valueId): void {
            $this->people->lock($personId);
            $basis = $this->access->authorize($actor, $personId, VaultRight::LogValue);
            $value = Str::isUuid($valueId) ? $this->access->values($actor, $personId)->find($valueId) : null;
            // A caregiver takes back only what they typed. What a lab or a doctor wrote is nobody's to delete.
            if ($value === null || ! in_array($value->source, ['report', 'wellness'], true) || ($basis === PersonBasis::Caregiver && $value->entered_by !== $actor->id)) {
                throw new NotFoundHttpException;
            }
            if ($value->folded_into_alert_id !== null || CriticalAlert::query()->where('observation_id', $value->id)->exists()) {
                throw new VaultProblem('value_has_alert', 409);
            }
            $value->update(['deleted_at' => $this->clock->now()]);
            $this->hidden->handle($personId, HiddenItemType::Observation, $value->id);
            $this->audit->audit('vault.value.deleted', $value);
        }, 3);
    }
}
