<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\DataRights;

use App\Core\Database\Casts\PgArray;
use App\Core\DataRights\HealthRecord\HealthRecordEnding;
use App\Core\DataRights\HealthRecord\HealthRecordPart;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Prescriptions with everything that hangs on them. One an order at a pharmacy was made from stays as long as the order, with the lines
 * that were ordered and nothing else: no diagnosis, no words, no PDF. The rule of the orders takes it with them.
 */
final readonly class PrescriptionRecord implements HealthRecordPart
{
    private const string VERSIONS = 'SELECT v.id FROM prescription_versions v JOIN prescriptions p ON p.id = v.prescription_id WHERE p.person_id = ? AND p.emptied_at IS NULL';

    public function order(): int
    {
        return 30;
    }

    public function rows(): array
    {
        return [
            'prescriptions paper WHERE paper.person_id = persons.id AND paper.emptied_at IS NULL',
            'medication_reminders alarms WHERE alarms.person_id = persons.id',
        ];
    }

    public function end(HealthRecordEnding $ending): void
    {
        $person = $ending->personId;
        $ending->delete('medication_reminders', 'person_id = ?');
        $ending->delete('prescription_private_conflicts', 'item_id IN (SELECT i.id FROM prescription_items i WHERE i.version_id IN ('.self::VERSIONS.'))
            OR hidden_item_id IN (SELECT i.id FROM prescription_items i WHERE i.version_id IN ('.self::VERSIONS.'))', [$person, $person]);
        foreach (['prescription_change_watch', 'prescription_starts', 'follow_up_plans'] as $table) {
            $ending->delete($table, 'version_id IN ('.self::VERSIONS.')');
        }
        $ending->filesGo(DB::table('prescription_versions')->whereRaw('id IN ('.self::VERSIONS.')', [$person])->pluck('pdf_file_id')->all());

        $this->emptyOrdered($ending);
        $left = 'version_id IN ('.self::VERSIONS.')';
        $ending->delete('prescription_shares', $left);
        // What stands under a version goes with it (ON DELETE CASCADE).
        $ending->delete('prescription_versions', 'id IN ('.self::VERSIONS.')');
        $ending->delete('prescriptions', 'person_id = ? AND emptied_at IS NULL');
    }

    /** The versions an order names, and the one a prescription stands on today: without it the label of the prescription would be wrong. */
    private function emptyOrdered(HealthRecordEnding $ending): void
    {
        $kept = array_column(DB::select('SELECT v.id FROM prescription_versions v JOIN prescriptions p ON p.id = v.prescription_id
            WHERE p.person_id = ? AND p.emptied_at IS NULL AND EXISTS (SELECT 1 FROM service_orders o JOIN prescription_versions w ON w.id = o.prescription_version_id WHERE w.prescription_id = p.id)
              AND (v.id = p.current_version_id OR EXISTS (SELECT 1 FROM service_orders o WHERE o.prescription_version_id = v.id))', [$ending->personId]), 'id');
        if ($kept === []) {
            return;
        }
        $ids = PgArray::literal(array_map(strval(...), $kept));
        foreach (['prescription_tests', 'prescription_warnings', 'prescription_item_ingredients'] as $table) {
            DB::delete("DELETE FROM {$table} WHERE version_id = ANY (?::uuid[])", [$ids]);
        }
        $ending->delete('prescription_items', 'version_id = ANY (?::uuid[]) AND NOT EXISTS (SELECT 1 FROM service_order_items line WHERE line.prescription_item_id = prescription_items.id)', [$ids]);
        DB::update('UPDATE prescription_items SET prior_evidence_vault_item_id = NULL, prior_evidence_confirmed = FALSE, instructions_bn = NULL WHERE version_id = ANY (?::uuid[])', [$ids]);
        // The other versions of these prescriptions go here, because afterwards their prescription counts as ended.
        $others = 'prescription_id IN (SELECT prescription_id FROM prescription_versions WHERE id = ANY (?::uuid[])) AND id <> ALL (?::uuid[])';
        $ending->delete('prescription_shares', "version_id IN (SELECT id FROM prescription_versions WHERE {$others})", [$ids, $ids]);
        $ending->delete('prescription_versions', $others, [$ids, $ids]);
        $erased = Crypt::encryptString(HealthRecordEnding::ERASED);
        $now = $ending->at->format('Y-m-d H:i:s.uP');
        // A signed row must hold these; what stood in them is gone.
        $ending->empty('prescription_versions', 'emptied_at = ?, diagnosis_enc = ?, safety_facts_enc = ?, patient_words_enc = ?, record_words_enc = ?,
            amend_reason = CASE WHEN amend_reason IS NULL THEN NULL ELSE ? END, cancel_reason = CASE WHEN cancel_reason IS NULL THEN NULL ELSE ? END,
            diagnosis_code = NULL, chief_complaint_enc = NULL, findings_enc = NULL, advice_bn = NULL, advice_en = NULL, pdf_file_id = NULL, check_number_enc = NULL',
            'id = ANY (?::uuid[])', [$now, $erased, $erased, $erased, $erased, HealthRecordEnding::ERASED, HealthRecordEnding::ERASED, $ids]);
        $ending->empty('prescriptions', 'emptied_at = ?', 'id IN (SELECT prescription_id FROM prescription_versions WHERE id = ANY (?::uuid[]))', [$now, $ids]);
    }
}
