<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Items;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Vault\Actions\Timeline\WriteTimelineEntry;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\TimelineRef;
use Illuminate\Support\Facades\DB;

/**
 * Changes the title, the kind or the day of an own upload (plan-WP-18 decision 18). The person of a paper never changes: that
 * would silently change who can read it.
 */
final class UpdateVaultItem
{
    public function __construct(
        private readonly LockVaultItem $lock,
        private readonly WriteTimelineEntry $timeline,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{title?: string, kind?: string, occurred_on?: string}  $changes
     * @param  string|null  $version  of the page the person saw
     */
    public function handle(User $actor, string $personId, string $itemId, array $changes, ?string $version): VaultItem
    {
        return DB::transaction(function () use ($actor, $personId, $itemId, $changes, $version): VaultItem {
            $item = $this->lock->handle($actor, $personId, $itemId, $version);
            $before = self::forAudit($item);

            // touch() alone moves updated_at, which is the version.
            $item->timestamps = false;
            $item->forceFill(array_intersect_key($changes, ['title' => 1, 'kind' => 1, 'occurred_on' => 1]))->save();
            ETag::touch('vault_items', $item->id);
            $item = VaultItem::query()->findOrFail($item->id);
            $this->timeline->handle($personId, 'report', TimelineRef::VaultItem, $item->id, DhakaTime::dayStart($item->occurred_on->format('Y-m-d')), $item->title);
            $this->audit->audit('vault.item.updated', $item, $before, [...self::forAudit($item), 'title_changed' => array_key_exists('title', $changes)]);

            return $item;
        }, 2);
    }

    /**
     * Never the title: it can name an illness.
     *
     * @return array<string, string>
     */
    private static function forAudit(VaultItem $item): array
    {
        return ['kind' => $item->kind, 'occurred_on' => $item->occurred_on->format('Y-m-d')];
    }
}
