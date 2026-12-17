<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The foreign keys that join the five WP-04 groups to each other, and the WP-03 columns that waited for a WP-04
 * table (plan-WP-04 decision 2, review items R5, R9, R10). Each group was built on its own, with these columns as
 * plain indexed uuids; every column here already has an index that leads with it.
 *
 * WP-03 pending (app/Core/README.md "FKs added later"): five consult links, the booking's checkout (composite: the
 * checkout must be FOR this booking), the booking's critical alert, and two refund links.
 * Between WP-04 groups: call drops to refunds and support tasks, a prescription item's prior evidence in the vault,
 * the vault item's consult (composite: same patient) and prescription version, three support links to consults, and a
 * due's booking (composite: same patient).
 * R5: one ledger entry per business source and kind, so a fee split, an earnings release or a settlement can never be
 * posted twice for the same thing (corrections excepted: each names the entry it fixes, already UNIQUE in WP-02).
 *
 * Every FK is ON DELETE RESTRICT: consults, refunds, checkouts and alerts are health or money records that are never
 * removed while something points at them.
 */
return new class extends Migration
{
    /** @var list<array{string, string, string}> table, constraint name, definition */
    private const array FOREIGN_KEYS = [
        // WP-03 columns that waited for WP-04 tables
        ['person_conditions', 'person_conditions_consult_id_foreign', 'FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT'],
        ['consent_records', 'consent_records_consult_id_foreign', 'FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT'],
        ['bookings', 'bookings_parent_consult_id_foreign', 'FOREIGN KEY (parent_consult_id) REFERENCES consults (id) ON DELETE RESTRICT'],
        ['referrals', 'referrals_from_consult_id_foreign', 'FOREIGN KEY (from_consult_id) REFERENCES consults (id) ON DELETE RESTRICT'],
        ['assist_sessions', 'assist_sessions_consult_id_foreign', 'FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT'],
        ['bookings', 'bookings_checkout_id_foreign', 'FOREIGN KEY (checkout_id, id) REFERENCES checkouts (id, purpose_id) ON DELETE RESTRICT'],
        ['bookings', 'bookings_critical_alert_id_foreign', 'FOREIGN KEY (critical_alert_id) REFERENCES critical_alerts (id) ON DELETE RESTRICT'],
        ['queue_entries', 'queue_entries_refund_id_foreign', 'FOREIGN KEY (refund_id) REFERENCES refunds (id) ON DELETE RESTRICT'],
        ['no_show_records', 'no_show_records_refund_id_foreign', 'FOREIGN KEY (refund_id) REFERENCES refunds (id) ON DELETE RESTRICT'],
        // Between WP-04 groups
        ['call_drops', 'call_drops_refund_id_foreign', 'FOREIGN KEY (refund_id) REFERENCES refunds (id) ON DELETE RESTRICT'],
        ['call_drops', 'call_drops_support_task_id_foreign', 'FOREIGN KEY (support_task_id) REFERENCES support_tasks (id) ON DELETE RESTRICT'],
        ['prescription_items', 'prescription_items_prior_evidence_vault_item_id_foreign', 'FOREIGN KEY (prior_evidence_vault_item_id) REFERENCES vault_items (id) ON DELETE RESTRICT'],
        ['vault_items', 'vault_items_consult_id_foreign', 'FOREIGN KEY (consult_id, person_id) REFERENCES consults (id, person_id) ON DELETE RESTRICT'],
        ['vault_items', 'vault_items_prescription_version_id_foreign', 'FOREIGN KEY (prescription_version_id) REFERENCES prescription_versions (id) ON DELETE RESTRICT'],
        ['complaints', 'complaints_consult_id_foreign', 'FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT'],
        ['support_tasks', 'support_tasks_consult_id_foreign', 'FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT'],
        ['reviews', 'reviews_consult_id_foreign', 'FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT'],
        ['patient_dues', 'patient_dues_booking_person_foreign', 'FOREIGN KEY (booking_id, person_id) REFERENCES bookings (id, person_id) ON DELETE RESTRICT'],
    ];

    public function up(): void
    {
        foreach (self::FOREIGN_KEYS as [$table, $name, $definition]) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} {$definition}");
        }

        DB::statement(
            "CREATE UNIQUE INDEX journal_entries_one_per_source ON journal_entries (book, kind, source_type, source_id)
             WHERE kind <> 'correction'"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS journal_entries_one_per_source');

        foreach (array_reverse(self::FOREIGN_KEYS) as [$table, $name]) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name}");
        }
    }
};
