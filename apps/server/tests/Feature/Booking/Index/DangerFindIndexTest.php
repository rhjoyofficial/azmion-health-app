<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Modules\Booking\Support\DangerGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\RuleSetFixtures;

uses(RefreshDatabase::class);

/* The one table group A writes: its two questions are answered by danger_sign_checks_person_index, also with many rows of others. */

beforeEach(function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
});

it('finds the checks of one person by its index', function (): void {
    [$other, $otherPerson] = BookingFixtures::signedUp();
    $list = RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns);
    DB::table('danger_sign_checks')->insert(array_map(fn (int $second): array => [
        'id' => (string) Str::uuid7(), 'person_id' => $otherPerson->id, 'checked_by_user_id' => $other->id, 'context' => 'booking', 'rule_set_id' => $list,
        'ticked_sign_ids' => '{}', 'outcome' => 'clear', 'created_at' => now()->subSeconds($second), 'updated_at' => now(),
    ], range(1, 1000)));
    BookingFixtures::clearCheck($this->user, $this->person->id);
    DB::statement('ANALYZE danger_sign_checks');
    $plan = fn (string $sql, array $values): string => collect(DB::select('EXPLAIN '.$sql, $values))->pluck('QUERY PLAN')->implode("\n");

    DB::enableQueryLog();
    expect(app(DangerGate::class)->clearCheck($this->person->id, $this->user->id))->not->toBeNull();
    $asked = collect(DB::getQueryLog())->last(fn (array $query): bool => str_contains($query['query'], 'danger_sign_checks'));

    expect($plan($asked['query'], $asked['bindings']))->toContain('danger_sign_checks_person_index')->not->toContain('Seq Scan on danger_sign_checks')
        ->and($plan('SELECT * FROM danger_sign_checks WHERE person_id = ? ORDER BY created_at DESC, id DESC LIMIT 1', [$this->person->id]))
        ->toContain('danger_sign_checks_person_index');
});
