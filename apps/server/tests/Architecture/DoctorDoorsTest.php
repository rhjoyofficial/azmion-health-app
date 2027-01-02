<?php

declare(strict_types=1);

use Tests\Architecture\Support\SourceScan;

/*
 * The doors of the frozen doctor tables (plan-WP-11 decision 49, lead decision R6 point 5). A row that nobody may delete
 * can be deleted only while a flag of the running transaction is set, and each flag has ONE writer. The migrations name
 * the flags because the guards read them. A file that is not built yet may be missing from the list of names found; a
 * file that is not on the list may never appear.
 */

const DOCTOR_DOORS = [
    // Erasing an application (group 3b).
    'dorodi.doctor_erase' => ['app/Modules/Doctors/Actions/Review/EraseDoctorApplication.php'],
    // A whole health record after its years: signed notes, prescriptions, messages. The guards ask for five years and a hold themselves (plan-WP-25).
    'dorodi.health_record_retention' => ['app/Core/DataRights/HealthRecord/HealthRecordRule.php'],
    // The older door of the messages of a call; 025041 took it out of the guard, so nothing opens it any more.
    'dorodi.call_messages_retention' => [],
    // Views of a recording and views of a video after their years, by the nightly deletion (plan-WP-25).
    'dorodi.recording_log_retention' => ['app/Modules/Calls/Retention/OldRecordingViews.php'],
    'dorodi.video_events_retention' => ['app/Modules/Education/Retention/OldVideoViews.php'],
    // The working data of a doctor who left (group 3b).
    'dorodi.doctor_left' => ['app/Modules/Doctors/Support/LeftDoctorData.php'],
    // The deletion of a person: the words of a doctor's emergency are emptied (plan-WP-19).
    'dorodi.person_erase' => ['app/Modules/DoctorPortal/Support/Interventions.php'],
    // sample:reset.
    'dorodi.sample_reset' => ['app/Core/Sample/SampleRunner.php'],
    // The rights of the admin role, by the seeder alone (plan-WP-09 decision 29).
    'dorodi.permission_seed' => ['database/seeders/Foundation/PermissionCatalogueSeeder.php'],
    // A chat, a complaint or a message of the contact page after its years (plan-WP-15 decision 40).
    'dorodi.support_retention' => ['app/Modules/Support/Support/SupportRetentionDoor.php'],
    // An incident after its years (plan-WP-24).
    'dorodi.incident_retention' => ['app/Modules/Admin/Support/IncidentRetentionDoor.php'],
];

const DOCTOR_DOOR_GUARDS = [
    'database/migrations/2026_12_22_011000_extend_doctor_tables.php',
    'database/migrations/2026_12_22_011020_create_fee_offers_and_fee_guard.php',
    // slots_taken_delete_guard: a taken slot of a sample doctor goes with sample:reset only.
    'database/migrations/2026_12_22_011030_extend_schedule_tables.php',
    // booking_history_guard: the history and the moves of a booking of a sample PERSON go with sample:reset only.
    'database/migrations/2026_12_24_012000_extend_bookings.php',
    // consent_records_guard: the consent of a sample PERSON to a consult goes with sample:reset only.
    'database/migrations/2026_12_24_012030_add_sample_door_to_consent_records.php',
    // Five guards of the money: rows of a sample PERSON, and only money of the practice bank, go with sample:reset only (MoneyDoorsTest).
    'database/migrations/2026_12_24_013016_add_doors_to_money_guards.php',
    // wallet_payouts_guard and wallet_adjustments_guard: money out of the wallet of a sample LOGIN, practice bank only (Wp13WalletSchemaTest).
    'database/migrations/2026_12_24_013020_create_wallet_payouts_and_holds.php',
    // doctors_is_sample_reset: the payouts and the duty pay of a sample DOCTOR go with sample:reset only (Wp13PayoutSchemaTest).
    'database/migrations/2026_12_24_013025_guard_payouts_and_extend_bank_files.php',
    // health_video_papers_guard: the promises and reviews of a sample video go with sample:reset only (plan-WP-23, 023020).
    'database/migrations/2026_12_25_023020_create_video_review_tables.php',
    // support_case_may_go: chats and complaints of a sample LOGIN, and what the retention ends; contact_messages_guard: sample messages.
    'database/migrations/2026_12_24_015020_create_what_people_tell_us.php',
    'database/migrations/2026_12_24_015025_guard_complaints.php',
    // booking_interventions_guard: what a doctor did with a booking of a sample PERSON goes with sample:reset only, and the erasure of a person
    // empties the reason and nothing else (Wp19SchemaTest).
    'database/migrations/2026_12_29_019005_extend_booking_interventions.php',
    // booking_history_guard again, with the door that 012000 gave it word for word; new is only "fits me", which is no door.
    'database/migrations/2026_12_29_019010_booking_moves_by_the_doctor.php',
    // call_messages_guard: a line beside the consult of a sample PERSON goes with sample:reset only (plan-WP-16, CallMessageSampleDoorTest).
    'database/migrations/2026_12_30_016100_add_sample_door_to_call_messages.php',
    // The same guard again with the same door for sample people, and a second one for the end of the years (plan-WP-25, RetentionRulesTest).
    'database/migrations/2026_12_31_025000_create_retention_runs.php',
    // health_record_may_end: the one door of the notes, prescriptions and messages of a record whose years are over (plan-WP-25, HealthRecordDoorsTest).
    'database/migrations/2026_12_31_025041_open_a_door_for_the_end_of_a_health_record.php',
    // incident_may_go: an incident that a sample LOGIN wrote down, and what the end of its years ends (plan-WP-24, Wp24IncidentSchemaTest).
    'database/migrations/2026_12_31_024015_guard_incidents.php',
    // service_orders_delete_guard, service_order_events_guard, service_order_items_frozen: an order of a sample PERSON at a partner goes with
    // sample:reset only (plan-WP-22, ServiceSampleTest).
    'database/migrations/2026_12_31_022015_add_sample_door_to_service_orders.php',
    // perks_refuse_delete_but_sample: codes used, discounts given back and waiting consults of a sample LOGIN (Wp14SchemaTest).
    'database/migrations/2026_12_30_014000_put_discounts_aside.php',
    // perks_refuse_delete_but_sample_login and the token book: tokens, steps and invites of a sample LOGIN (Wp14bSchemaTest, MoneySampleTest).
    'database/migrations/2026_12_31_014025_let_sample_tokens_go.php',
    // role_permissions_adm_guard.
    'database/migrations/2026_12_16_009020_add_role_guards.php',
    // owner_door_open: all of them that ask for sample_reset or permission_seed ask it, and it opens for the owner only (SmallAccountSchemaTest).
    'database/migrations/2026_12_31_025051_open_sample_doors_only_for_the_owner.php',
];

/** @return list<string> the server files that hold this text, relative to apps/server */
function wp11kb_files_with(string $text): array
{
    $root = strlen(dirname(__DIR__, 2)) + 1;
    $found = [];
    foreach (SourceScan::serverFiles(['app', 'database', 'routes', 'config']) as $path) {
        if (str_contains((string) file_get_contents($path), $text)) {
            $found[] = str_replace('\\', '/', substr($path, $root));
        }
    }

    return $found;
}

test('a door of the doctor tables is opened by its one writer and read by the guards only', function (string $flag, array $writers): void {
    $found = wp11kb_files_with($flag);

    expect(array_values(array_diff($found, $writers, DOCTOR_DOOR_GUARDS)))->toBe([], "{$flag} is named by a file that may not open it")
        ->and(array_intersect($found, DOCTOR_DOOR_GUARDS))->not->toBe([], "{$flag}: no guard reads it");
})->with(array_map(fn (string $flag, array $writers): array => [$flag, $writers], array_keys(DOCTOR_DOORS), DOCTOR_DOORS));

test('a guard only asks whether a door is open: no migration opens one', function (string $file): void {
    $code = (string) file_get_contents(dirname(__DIR__, 2).'/'.$file);

    // Each mention of a flag in the code is the question current_setting(flag, true) or owner_door_open(flag, table); what is left over would be an opener.
    $code = (string) preg_replace(['~/\*.*?\*/~s', '~^\s*(//|--|\*).*$~m', "~current_setting\('dorodi\.[a-z_]+', true\)~", "~owner_door_open\('dorodi\.[a-z_]+', ~"], '', $code);
    expect($code)->not->toContain('dorodi.')->not->toMatch('/set_config|\bSET\s+(LOCAL|SESSION)\b/i');
})->with(DOCTOR_DOOR_GUARDS);

test('no other door exists: every flag of ours that a guard reads is on the list', function (): void {
    $read = [];
    foreach (DOCTOR_DOOR_GUARDS as $file) {
        preg_match_all("/current_setting\\('(dorodi\\.[a-z_]+)'/", (string) file_get_contents(dirname(__DIR__, 2).'/'.$file), $names);
        $read = [...$read, ...$names[1]];
    }

    expect(array_values(array_unique($read)))->toEqualCanonicalizing(array_keys(DOCTOR_DOORS));
});

test('the runner of the sample reset is the one that opens its door', function (): void {
    expect(wp11kb_files_with('dorodi.sample_reset'))->toContain('app/Core/Sample/SampleRunner.php');
});

/** @return list<string> the places in $code that write `credentials_valid_until`: an array key, a property, a SET */
function wp11kb_validity_writes(string $code): array
{
    preg_match_all('/[\'"]credentials_valid_until[\'"]\s*=>\s*(?!AuditField::|[\'"]immutable_date[\'"])\S+|->credentials_valid_until\s*=(?![=>])|\bset\b[^;]*?\bcredentials_valid_until\s*=/i', $code, $found);

    return $found[0];
}

test('the end of a registration on the doctor is written by its trigger alone (R10 (h))', function (): void {
    $writers = [];
    foreach (SourceScan::serverFiles(['app', 'database/sample', 'database/seeders', 'routes']) as $path) {
        if (wp11kb_validity_writes((string) file_get_contents($path)) !== []) {
            $writers[] = basename($path);
        }
    }

    expect($writers)->toBe([]);
});

test('the scan for that rule sees each way of writing and no reading', function (string $code, bool $isWrite): void {
    expect(wp11kb_validity_writes($code) !== [])->toBe($isWrite);
})->with([
    ["\$doctor->update(['credentials_valid_until' => \$end]);", true],
    ['$doctor->credentials_valid_until = $end;', true],
    ["DB::update('UPDATE doctors SET is_hidden = true, credentials_valid_until = ? WHERE id = ?');", true],
    ["'credentials_valid_until' => 'immutable_date',", false],
    ["'credentials_valid_until' => AuditField::Clear,", false],
    ["->where('credentials_valid_until', '>=', \$today)", false],
    ['if ($doctor->credentials_valid_until === null) {', false],
]);
