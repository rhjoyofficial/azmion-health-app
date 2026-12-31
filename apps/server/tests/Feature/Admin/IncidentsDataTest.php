<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Support\IncidentRetentionDoor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\IncidentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SupportFixtures;

uses(RefreshDatabase::class);

/* What a deletion and the end of the years do with an incident (plan-WP-24, "Personal data map" and "Erasing"). */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->lead = AccessFixtures::staff(['ML'], 'Lina Lead');
});

it('keeps an incident with its words when the patient is deleted, says so, and the login behind it is empty', function (): void {
    [, $person] = PeopleFixtures::patient('Rahima Begum');
    $incident = IncidentFixtures::acted($this->lead, ['person_id' => $person->id, 'description_enc' => 'The dose was too high.']);
    $outcome = ErasureFixtures::outcome(ErasureFixtures::run(ErasureFixtures::due($this->clock, $person)));

    expect($outcome['incidents'][0])->toStartWith('1 kept')->and($outcome['incident_events'][0])->toStartWith('3 kept')
        ->and($incident->refresh())->description_enc->toBe('The dose was too high.')->root_cause_enc->toBe(IncidentFixtures::CAUSE)
        ->and((array) DB::table('users')->where('id', $person->user_id)->first(['status', 'phone_hash']))->toBe(['status' => 'erased', 'phone_hash' => null])
        ->and(json_encode(SupportFixtures::page($this->lead, "/admin/incidents/{$incident->id}")))->not->toContain('Rahima');
});

it('ends an incident with its lines at the end of its years, one at a time, and never one that is held', function (): void {
    $door = app(IncidentRetentionDoor::class);
    $long = CarbonImmutable::now()->subYears(6);
    [, $held] = PeopleFixtures::patient('Karim Uddin');
    LegalHold::factory()->create(['person_id' => $held->id]);
    $kept = IncidentFixtures::closed($this->lead, ['person_id' => $held->id], $long);
    $old = IncidentFixtures::closed($this->lead, [], $long);

    expect($door->end($kept->id))->toBeFalse()->and($door->end($old->id))->toBeTrue()->and($door->end($old->id))->toBeFalse()
        ->and(Incident::query()->pluck('id')->all())->toBe([$kept->id])->and(DB::table('incident_events')->where('incident_id', $old->id)->count())->toBe(0)
        ->and(DB::scalar("SELECT coalesce(current_setting('dorodi.incident_retention', true), '')"))->toBe('');
});
