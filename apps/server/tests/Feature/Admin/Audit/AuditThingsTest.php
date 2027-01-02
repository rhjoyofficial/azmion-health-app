<?php

declare(strict_types=1);

use App\Core\DataRights\ThingsOfPeople;
use App\Modules\Admin\Support\Audit\AuditThings;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\RightsFixtures;

/* Which things of the audit log are open: only those that no patient stands behind, asked from the tables themselves (plan-WP-24 decision 18). */

/** @return array<string, list<string>> table => the tables it points at */
function audit24_pointsAt(): array
{
    $found = [];
    foreach (DB::select("SELECT c.relname AS child, f.relname AS parent FROM pg_constraint k JOIN pg_class c ON c.oid = k.conrelid JOIN pg_class f ON f.oid = k.confrelid
        JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = current_schema() WHERE k.contype = 'f' AND NOT c.relispartition") as $one) {
        $found[$one->child][] = $one->parent;
    }

    return $found;
}

it('opens no table that a patient stands behind', function (): void {
    $points = audit24_pointsAt();
    // Everything that leads to a person, over as many tables as it takes, and every table the map of the data of people names for a patient.
    // Not on through `files`: a file says itself whose it is, and the photo of a doctor is one too.
    $rows = array_filter((require database_path('data/person-data-map.php'))['rows'], fn (array $row): bool => $row['subject'] === 'person');
    $ofPatients = array_values(array_unique(['persons', 'support_threads', ...array_map(fn (string $column): string => explode('.', $column)[0], array_keys($rows))]));
    $ofPatients = array_values(array_diff($ofPatients, ['users']));
    do {
        $before = count($ofPatients);
        foreach ($points as $table => $parents) {
            if (! in_array($table, $ofPatients, true) && array_intersect(array_diff($parents, ['files']), $ofPatients) !== []) {
                $ofPatients[] = $table;
            }
        }
    } while (count($ofPatients) > $before);

    expect($ofPatients)->toContain('bookings')->toContain('prescription_items')->toContain('payments')
        ->and(array_values(array_intersect(AuditThings::OPEN, $ofPatients)))->toBe([]);
});

it('names tables that are there, each once, and a clinical one is never open', function (): void {
    $all = AuditThings::kinds(false);
    expect(array_filter($all, fn (string $table): bool => ! Schema::hasTable($table)))->toBe([])
        ->and(array_unique($all))->toHaveCount(count($all))->and($all)->not->toContain('persons')
        ->and(array_intersect(AuditThings::kinds(true), AuditThings::OPEN))->toBe([]);
});

it('knows the things that the office and the system write lines about, so that none stands there as another thing', function (string $table): void {
    expect(AuditThings::kinds(false))->toContain($table);
})->with(['access_grants', 'assist_sessions', 'call_messages', 'consent_records', 'export_jobs', 'fraud_signals', 'invite_redemptions', 'perk_credits', 'perk_returns', 'privacy_rules']);

it('has a word for each kind in both languages', function (string $locale): void {
    $words = json_decode((string) file_get_contents(lang_path("json/admin_audit/{$locale}.json")), true);
    foreach (AuditThings::kinds(false) as $kind) {
        expect($words)->toHaveKey("admin_audit.kind.{$kind}");
    }
})->with(['bn', 'en']);

it('finds what belongs to people through the foreign keys, and nothing of others', function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    [$holder, $own, , $child] = RightsFixtures::family();
    $booking = Booking::factory()->create(['person_id' => $child->id, 'status' => 'completed']);
    $consult = Consult::factory()->closed()->create(['booking_id' => $booking->id]);
    $recording = Recording::factory()->create(['consult_id' => $consult->id]);
    $other = Booking::factory()->create();
    $found = app(ThingsOfPeople::class)->ids([$own->id, $child->id], [$holder->id]);

    expect($found)->toContain($own->id)->toContain($child->id)->toContain($holder->id)->toContain($booking->id)->toContain($consult->id)->toContain($recording->id)
        ->not->toContain($other->id)->not->toContain($other->person_id)->and(app(ThingsOfPeople::class)->ids([], []))->toBe([]);
});
