<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\SwitchedOff;
use App\Modules\Vault\Contracts\PartnerOrderRight;
use App\Modules\Vault\Models\VaultItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reports that a lab took back after a doctor had read them (plan-WP-22 decision 17): a decision may rest on such a paper, so it does not
 * vanish. The person and that doctor see that it is gone and what it was called, never its pictures. The person sees it too when values were
 * typed from it: these stay, and only the person can say whether they are right. That a doctor has read it says the
 * access log, asked anew each time, so a doctor who opened it in the same second counts too.
 */
final class WithdrawnReports
{
    /** How long the line stays with the doctor, as long as an ended share stays with the patient. */
    private const int DOCTOR_DAYS = 30;

    private const int MOST = 20;

    private const string READ_BY_DOCTOR = "EXISTS (SELECT 1 FROM access_logs seen WHERE seen.person_id = vault_items.person_id AND seen.subject_type = 'vault_items'
        AND seen.subject_id = vault_items.id AND seen.basis IN ('share','consult','emergency')";

    private const string HAS_VALUES = 'EXISTS (SELECT 1 FROM observations typed WHERE typed.person_id = vault_items.person_id AND typed.vault_item_id = vault_items.id AND typed.deleted_at IS NULL)';

    public function __construct(private readonly PartnerOrderRight $orders, private readonly Clock $clock) {}

    /**
     * For the own side alone; the caller has asked.
     *
     * @return list<array{title: string, lab: string|null, withdrawnAt: string}>
     */
    public function ofPerson(string $personId): array
    {
        return array_map(static fn (array $row): array => ['title' => $row['title'], 'lab' => $row['lab'], 'withdrawnAt' => $row['withdrawnAt']], $this->rows(
            VaultItem::query()->where('vault_items.person_id', $personId)->whereNotNull('vault_items.withdrawn_at')
                ->whereRaw('('.self::READ_BY_DOCTOR.') OR '.self::HAS_VALUES.')')
                ->orderByDesc('vault_items.withdrawn_at')->orderByDesc('vault_items.id')->limit(self::MOST)->get(),
        ));
    }

    /**
     * What this doctor has read and must not lean on any more. Nothing for a doctor who may read no records now, whoever asks.
     *
     * @return list<array{title: string, lab: string, withdrawnAt: string, person: string}>
     */
    public function readBy(User $doctor): array
    {
        if (ApprovedDoctor::idOf($doctor) === null) {
            return [];
        }

        $rows = $this->rows(VaultItem::query()->join('persons as p', 'p.id', '=', 'vault_items.person_id')->whereRaw(SwitchedOff::openSql('p'))
            ->where('vault_items.withdrawn_at', '>', $this->clock->now()->subDays(self::DOCTOR_DAYS))
            ->whereRaw(self::READ_BY_DOCTOR.' AND seen.user_id = ?)', [$doctor->id])
            ->orderByDesc('vault_items.withdrawn_at')->orderByDesc('vault_items.id')->limit(self::MOST)->select('vault_items.*')->addSelect('p.display_name AS person_name')->get());

        return array_map(static fn (array $row): array => [...$row, 'lab' => (string) $row['lab']], $rows);
    }

    /** @return list<string> the logins of the doctors who have opened this paper */
    public function doctorsWhoRead(string $personId, string $itemId): array
    {
        return array_values(DB::table('access_logs')->where('person_id', $personId)->where('subject_type', 'vault_items')->where('subject_id', $itemId)
            ->whereIn('basis', ['share', 'consult', 'emergency'])->distinct()->pluck('user_id')->map(static fn (mixed $id): string => (string) $id)->all());
    }

    /**
     * @param  Collection<int, VaultItem>  $items
     * @return list<array{title: string, lab: string|null, withdrawnAt: string, person: string}>
     */
    private function rows(Collection $items): array
    {
        $labs = $this->orders->partnerNames(array_values($items->pluck('service_order_id')->filter()->unique()->all()));

        return array_values($items->map(static fn (VaultItem $item): array => [
            'title' => $item->title, 'lab' => $labs[$item->service_order_id] ?? null,
            'withdrawnAt' => (string) $item->withdrawn_at?->toIso8601ZuluString(), 'person' => (string) $item->getAttribute('person_name'),
        ])->all());
    }
}
