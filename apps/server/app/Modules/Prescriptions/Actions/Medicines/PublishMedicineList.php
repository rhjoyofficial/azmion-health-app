<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Medicines;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Prescriptions\Models\MedicineImportBatch;
use App\Modules\Prescriptions\Support\RxProblem;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** The second person puts a loaded list in the place of the one in use, in one step. A medicine that is not in it can no longer be chosen; it is never deleted. */
final class PublishMedicineList
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @throws RxProblem second_person, list_not_loaded */
    public function handle(User $by, string $batchId, string $reason): MedicineImportBatch
    {
        return DB::transaction(function () use ($by, $batchId, $reason): MedicineImportBatch {
            // Both lists in the order of their ids: two people who publish at once wait for each other.
            foreach (MedicineImportBatch::query()->where('status', 'active')->orWhere('id', $batchId)->orderBy('id')->pluck('id') as $id) {
                DB::update('UPDATE medicine_import_batches SET updated_at = updated_at WHERE id = ?', [$id]);
            }
            $batch = MedicineImportBatch::query()->findOrFail($batchId);
            if ($batch->status !== 'loaded') {
                throw new RxProblem('list_not_loaded');
            }
            if ($batch->imported_by === $by->id || DB::scalar('SELECT users_same_person(?, ?)', [$batch->imported_by, $by->id]) === true) {
                throw new RxProblem('second_person', 403);
            }
            $old = MedicineImportBatch::query()->where('status', 'active')->first();
            $old?->update(['status' => 'replaced']);
            $batch->update(['status' => 'active']);
            $in = static fn (Builder $members) => $members->selectRaw('1')->from('medicine_batch_members as b')->whereColumn('b.medicine_id', 'medicines.id')->where('b.batch_id', $batch->id);
            DB::table('medicines')->where('is_active', true)->whereNotExists($in)->update(['is_active' => false]);
            DB::table('medicines')->where('is_active', false)->whereExists($in)->update(['is_active' => true]);
            $this->audit->audit('medicines.published', $batch, ['active' => $old?->id], ['active' => $batch->id, 'row_count' => $batch->row_count], $reason);

            return $batch;
        }, 3);
    }
}
