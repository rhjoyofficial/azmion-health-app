<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Shares;

use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Vault\Models\VaultItem;

/**
 * "My shares" (plan-WP-18 decision 41): what doctors can open now, and what ended in the last 30 days, with the titles of the
 * papers that are still there. For the own side; the caller has asked. A deleted paper has no title on any page.
 */
final class ListShares
{
    public function __construct(private readonly DoctorShares $shares) {}

    /** @return array{live: list<DoctorShare>, ended: list<DoctorShare>, titles: array<string, string>} titles by paper id */
    public function handle(string $personId): array
    {
        $live = $this->shares->live($personId);
        $ended = $this->shares->ended($personId);

        return ['live' => $live, 'ended' => $ended, 'titles' => self::titles($personId, [...$live, ...$ended])];
    }

    /**
     * What this doctor can read now, paper by paper, the soonest end first.
     *
     * @return list<DoctorShare>
     */
    public function ofDoctor(string $personId, string $doctorId): array
    {
        return array_values(array_filter($this->shares->live($personId),
            fn (DoctorShare $share): bool => $share->doctorId === strtolower($doctorId) && $share->itemId !== null));
    }

    /**
     * @param  list<DoctorShare>  $shares
     * @return array<string, string>
     */
    public static function titles(string $personId, array $shares): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (DoctorShare $share): ?string => $share->itemId, $shares))));

        /** @var array<string, string> $titles */
        $titles = $ids === [] ? [] : VaultItem::query()->where('person_id', $personId)->where('status', 'active')->whereIn('id', $ids)->pluck('title', 'id')->all();

        return $titles;
    }
}
