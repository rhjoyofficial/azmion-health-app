<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Timeline;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Support\TimelineRef;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Database\Eloquent\Builder;

/**
 * The timeline of a person for one reader, the newest event first (plan-WP-18 decision 24). A line is asked for by what it
 * points at, not by its kind: a photo of a prescription is a paper of the vault, not a signed prescription. What is not
 * named here is shown to the own side only.
 */
final class ReadTimeline
{
    public function __construct(
        private readonly VaultAccess $access,
        private readonly PersonGuard $guard,
        private readonly PrivacyFilter $privacy,
    ) {}

    /** @return Paginated<TimelineEntry> */
    public function handle(User $viewer, string $personId, ListQuery $query): Paginated
    {
        $basis = $this->access->authorize($viewer, $personId, VaultRight::Read);
        $entries = TimelineEntry::query()->where('timeline_entries.person_id', $personId)->where(function (Builder $lines) use ($viewer, $personId, $basis): void {
            $lines->where(fn (Builder $papers) => $papers->where('timeline_entries.ref_type', TimelineRef::VaultItem->value)
                ->whereIn('timeline_entries.ref_id', $this->access->items($viewer, $personId)->select('vault_items.id')));
            if (VaultRight::isOwnSide($basis)) {
                $lines->orWhere('timeline_entries.ref_type', '<>', TimelineRef::VaultItem->value);

                return;
            }
            foreach ($this->refsOf($viewer, $personId) as $ref) {
                $lines->orWhere(fn (Builder $events) => $events->where('timeline_entries.ref_type', $ref->value)
                    ->whereNotIn('timeline_entries.ref_id', $this->hiddenIds($viewer, $personId, $ref)));
            }
        });

        return $query->defaultSort('-occurred_at')->cursor($entries);
    }

    /**
     * What this reader may see beside the papers.
     *
     * @return list<TimelineRef>
     */
    private function refsOf(User $viewer, string $personId): array
    {
        $needs = [
            [TimelineRef::Observation, Scope::VaultAll],
            [TimelineRef::Consult, Scope::Consults],
            [TimelineRef::Prescription, Scope::Prescriptions],
            [TimelineRef::ServiceOrder, Scope::Bookings],
        ];

        return array_column(array_filter($needs, fn (array $need): bool => $this->guard->basisOf($viewer, $personId, $need[1]) !== null), 0);
    }

    /** @return list<string> */
    private function hiddenIds(User $viewer, string $personId, TimelineRef $ref): array
    {
        $type = match ($ref) {
            TimelineRef::VaultItem => HiddenItemType::VaultItem,
            TimelineRef::Observation => HiddenItemType::Observation,
            TimelineRef::Consult => HiddenItemType::Consult,
            TimelineRef::Prescription => HiddenItemType::Prescription,
            // An order cannot be hidden.
            TimelineRef::ServiceOrder => null,
        };

        return $type === null ? [] : $this->privacy->hiddenIds($viewer, $personId, $type->value);
    }
}
