<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Items;

use App\Core\Time\Clock;
use App\Modules\Vault\Actions\Timeline\WriteTimelineEntry;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\TimelineRef;
use App\Modules\Vault\Support\VaultItemKind;
use Carbon\CarbonImmutable;

/**
 * Lays a prescription that was signed here into the health records, with its line on the time line (plan-WP-17 decision 36). One row for one
 * prescription: a change moves it to the new version, so the records always lead to the paper that counts. Called by the Prescriptions
 * module inside the transaction that signs, which holds the person and the prescription. The own side can neither rename nor delete it
 * (LockVaultItem), and what hides it is the rule of the prescription (PaperOfPrescription).
 */
final readonly class CreateSystemVaultItem
{
    public function __construct(private WriteTimelineEntry $timeline, private Clock $clock) {}

    /**
     * @param  string  $title  fixed words and a date: no doctor, no illness and no medicine
     * @param  string  $day  of the signature in Dhaka, "2027-01-15"
     * @param  string  $signedBy  the login of the doctor
     */
    public function handle(string $personId, string $prescriptionId, string $versionId, string $title, string $day, CarbonImmutable $signedAt, string $signedBy): VaultItem
    {
        $item = VaultItem::query()->where('person_id', $personId)->where('source', 'system')
            ->whereIn('prescription_version_id', fn ($of) => $of->select('id')->from('prescription_versions')->where('prescription_id', $prescriptionId))
            ->first() ?? new VaultItem(['person_id' => $personId, 'kind' => VaultItemKind::Prescription->value, 'source' => 'system', 'status' => 'active']);
        if ($item->prescription_version_id !== $versionId) {
            // The file is of the version before; the new one gets its own when it is made.
            $item->fill(['prescription_version_id' => $versionId, 'file_id' => null, 'title' => $title, 'occurred_on' => $day, 'uploaded_by' => $signedBy])->save();
        }
        $this->timeline->handle($personId, 'prescription', TimelineRef::Prescription, $prescriptionId, $signedAt, $title);

        return $item;
    }

    /** The paper is made: a copy of the records holds it from now on. Nothing happens when the prescription has moved on meanwhile. */
    public function giveFile(string $versionId, string $fileId): void
    {
        VaultItem::query()->where('prescription_version_id', $versionId)->where('source', 'system')->whereNull('file_id')
            ->toBase()->update(['file_id' => $fileId, 'updated_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
    }
}
