<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * Columns that point at a table a later work package builds (plan-WP-03 and plan-WP-04 decision 1; app/Core/README.md
 * "FKs added later"). While the target table is missing the column is a plain indexed uuid. The moment the target
 * exists, the FK must exist too: this test then fails until the WP that built the target adds it.
 * Remove a line only together with the migration that adds its FK.
 */
const PENDING_FOREIGN_KEYS = [
    // column => target table (WP that builds the target). The WP-04 targets were joined in migration 2026_12_13_001100.
    'persons.upazila_id' => 'areas', // WP-05
    'bookings.upazila_id' => 'areas', // WP-05
    'bookings.entitlement_usage_id' => 'entitlement_usages', // WP-05
    'voice_notes.summary_draft_id' => 'ai_drafts', // WP-05
    // plan-WP-04 decision 1
    'prescription_versions.ai_draft_id' => 'ai_drafts', // WP-05
    'prescription_shares.partner_id' => 'partners', // WP-05
    'hospitals.partner_id' => 'partners', // WP-05
    'prescription_shares.service_order_id' => 'service_orders', // WP-05
    'vault_items.service_order_id' => 'service_orders', // WP-05
    'critical_alerts.doctor_chat_id' => 'doctor_chats', // WP-05
    'checkouts.loyalty_tier_id' => 'loyalty_tiers', // WP-05
    'patient_dues.booking_intervention_id' => 'booking_interventions', // WP-05
    'helplines.area_id' => 'areas', // WP-05
    'hospitals.upazila_id' => 'areas', // WP-05
];

function pendingFkExists(string $table, string $column, string $target): bool
{
    return DB::selectOne(
        "SELECT 1 FROM pg_constraint c
         JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
         WHERE c.contype = 'f' AND c.conrelid = ?::regclass AND a.attname = ? AND c.confrelid = ?::regclass",
        [$table, $column, $target],
    ) !== null;
}

it('keeps every pending column a plain indexed uuid until its target table exists, then requires the FK', function (): void {
    $problems = [];

    foreach (PENDING_FOREIGN_KEYS as $qualified => $target) {
        [$table, $column] = explode('.', $qualified);
        $type = DB::selectOne(
            "SELECT udt_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? AND column_name = ?",
            [$table, $column],
        );
        if ($type === null || $type->udt_name !== 'uuid') {
            $problems[] = "{$qualified}: missing or not uuid";

            continue;
        }

        $indexed = DB::selectOne(
            'SELECT 1 FROM pg_index i JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0]
             WHERE i.indrelid = ?::regclass AND a.attname = ?',
            [$table, $column],
        ) !== null;
        if (! $indexed) {
            $problems[] = "{$qualified}: no index";
        }

        $targetExists = DB::selectOne('SELECT to_regclass(?) AS t', ["public.{$target}"])->t !== null;
        if ($targetExists && ! pendingFkExists($table, $column, $target)) {
            $problems[] = "{$qualified}: {$target} exists now, add the FK and remove this line";
        }
    }

    expect($problems)->toBe([]);
});
