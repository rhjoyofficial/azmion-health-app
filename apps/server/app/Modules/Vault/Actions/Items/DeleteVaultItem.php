<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Items;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\ForgetHiddenItem;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\SensitiveAction;
use App\Modules\Vault\Actions\Timeline\RemoveTimelineEntry;
use App\Modules\Vault\Support\TimelineRef;
use Illuminate\Support\Facades\DB;

/**
 * Takes an own upload out of every read (plan-WP-18 decision 19). The status alone does that; title and files stay for
 * PurgeDeletedVaultFilesJob, because a legal hold must be able to keep both.
 */
final class DeleteVaultItem
{
    public function __construct(
        private readonly SensitiveAction $sensitive,
        private readonly LockVaultItem $lock,
        private readonly DoctorShares $shares,
        private readonly RemoveTimelineEntry $timeline,
        private readonly ForgetHiddenItem $hidden,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  string|null  $version  of the page the person saw */
    public function handle(User $actor, string $personId, string $itemId, ?string $version): void
    {
        $this->sensitive->check($actor);
        DB::transaction(function () use ($actor, $personId, $itemId, $version): void {
            $item = $this->lock->handle($actor, $personId, $itemId, $version);
            $item->forceFill(['status' => 'deleted', 'deleted_at' => $this->clock->now()])->save();
            $this->shares->endOfItem($personId, $item->id, 'vault item deleted');
            $this->timeline->handle(TimelineRef::VaultItem, $item->id);
            $this->hidden->handle($personId, HiddenItemType::VaultItem, $item->id);
            $this->audit->audit('vault.item.deleted', $item);
        }, 2);
    }
}
