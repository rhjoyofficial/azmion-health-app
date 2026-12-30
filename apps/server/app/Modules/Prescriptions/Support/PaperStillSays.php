<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\MessageAbout;
use App\Models\User;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Carbon\CarbonImmutable;

/**
 * News about a prescription, asked again a moment before its SMS leaves (plan-WP-17, "Interfaces"): is this version still the newest one and
 * does it still say so, and may this login still read it? For a private note also: may it see the hidden medicine, and is it still unread?
 */
final readonly class PaperStillSays implements MayStillHear, StillTrue
{
    /** @param  bool  $ofNote  the circle of a private note */
    public function __construct(private PrescriptionNotices $notices, private PrivateNotes $notes, private bool $ofNote = false) {}

    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        $version = PrescriptionVersion::query()->find($id);
        if ($version === null || PrescriptionVersion::query()->where('prescription_id', $version->prescription_id)->where('version_no', '>', $version->version_no)->whereNotNull('signed_at')->exists()) {
            return false;
        }

        return match ($templateKey) {
            'prescription.cancelled' => $version->status === 'cancelled',
            'prescription.note' => $version->status === 'signed' && $this->unread($id),
            default => $version->status === 'signed',
        };
    }

    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        $prescription = $about?->type !== PrescriptionNotices::ABOUT || $personId === null ? null
            : Prescription::query()->where('person_id', $personId)->whereIn('id', PrescriptionVersion::query()->select('prescription_id')->whereKey($about->id))->first();
        $user = $prescription === null ? null : array_find($this->notices->readers($prescription), static fn (User $one): bool => $one->id === $userId);

        return $user !== null && (! $this->ofNote || $this->notes->of($user, (string) $personId, (string) $about?->id)
            ->contains(static fn (PrivateNote $note): bool => $note->isSerious && ! $note->isRead));
    }

    private function unread(string $versionId): bool
    {
        return PrivateNotes::rows()->where('line.version_id', $versionId)->where('prescription_private_conflicts.serious', true)->whereNull('prescription_private_conflicts.read_at')->exists();
    }
}
