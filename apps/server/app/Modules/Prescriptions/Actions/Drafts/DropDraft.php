<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Drafts;

use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Throws the draft of a consult away, inside the transaction of whoever closes the consult or cancels (plan-WP-17, "States"). A
 * prescription that was never signed goes with it and leaves a hole in the numbers; a change alone leaves the signed version as it was.
 */
final class DropDraft
{
    public function handle(Prescription $prescription): bool
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('a draft is dropped together with what makes it useless');
        }
        $draft = PrescriptionVersion::query()->where('prescription_id', $prescription->id)->where('status', 'draft')->first();
        if ($draft === null) {
            return false;
        }
        $draft->delete();
        if ($prescription->status === 'draft') {
            $prescription->delete();
        }

        return true;
    }
}
