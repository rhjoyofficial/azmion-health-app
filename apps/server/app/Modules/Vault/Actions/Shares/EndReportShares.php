<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Shares;

use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Vault\Models\VaultItem;
use Carbon\CarbonImmutable;

/**
 * The doctor has answered a report after a consult (plan-WP-17 decision 39): its papers close at $end, or at once when that is over. Only a
 * share that still has the end the report gave it: one that the family has made longer since is their own word and stays.
 *
 * It asks nobody's right, because it only takes away. Inside the transaction of the caller, who holds the person.
 */
final readonly class EndReportShares
{
    public function __construct(private DoctorShares $shares) {}

    /**
     * @param  list<string>  $fileIds  the papers of the report
     * @param  CarbonImmutable  $given  the end that the report gave its shares
     */
    public function handle(string $personId, string $doctorId, array $fileIds, CarbonImmutable $given, CarbonImmutable $end): void
    {
        $items = VaultItem::query()->where('person_id', $personId)->whereIn('file_id', $fileIds)->pluck('id')->all();
        foreach ($this->shares->live($personId) as $share) {
            if ($share->doctorId === $doctorId && $share->scope === Scope::VaultItem->value && in_array($share->itemId, $items, true)
                && $share->endsAt->getTimestamp() === $given->getTimestamp()) {
                $this->shares->endEarlier($personId, $share->id, $end, 'report_answered');
            }
        }
    }
}
