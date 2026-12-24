<?php

declare(strict_types=1);

use App\Modules\Vault\Models\TimelineEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPagesContract;
use Tests\Support\VaultPapers;

/* plan-WP-18 decision 24: the timeline of a person, newest first. Who sees which line is TimelineScopeTest. */

beforeEach(function (): void {
    $this->withoutVite(); // the page files come with the page group: here the props are what counts
    $this->clock = VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->url = "/app/people/{$this->person->id}/vault/timeline";
});

/** @param array<string, mixed> $values */
function tltEntry(string $personId, array $values): TimelineEntry
{
    return TimelineEntry::factory()->create($values + ['person_id' => $personId, 'ref_type' => 'consult', 'kind' => 'consult', 'ref_id' => (string) Str::uuid7(), 'title' => 'Consult']);
}

it('shows papers and events in the order of their day, and opens the papers', function (): void {
    $paper = VaultPapers::paper($this->person, 1, ['title' => 'Blood test', 'occurred_on' => '2027-01-05']);
    // 23:30 UTC of the 5th is the 6th in Dhaka.
    tltEntry($this->person->id, ['occurred_at' => '2027-01-05 23:30:00+00']);
    tltEntry($this->person->id, ['occurred_at' => '2026-12-31 10:00:00+00', 'kind' => 'lab_order', 'ref_type' => 'service_order', 'title' => 'Lab order']);
    PeopleFixtures::web($this->user);

    [$component, $props] = PeopleFixtures::page($this->url);

    expect($component)->toBe('patient/vault/timeline')
        ->and(VaultPagesContract::mismatchesFor($component, $props, true))->toBe([])
        ->and($props['personName'])->toBe($this->person->display_name)
        ->and($props['backUrl'])->toBe("/app/people/{$this->person->id}/vault")
        ->and($props['entries']['data'])->toBe([
            ['kind' => 'consult', 'title' => 'Consult', 'occurredOn' => '2027-01-06', 'url' => null],
            ['kind' => 'report', 'title' => 'Blood test', 'occurredOn' => '2027-01-05', 'url' => "/app/people/{$this->person->id}/vault/items/{$paper->id}"],
            ['kind' => 'lab_order', 'title' => 'Lab order', 'occurredOn' => '2026-12-31', 'url' => null],
        ]);
});

it('pages without a gap or a double, also inside one moment', function (): void {
    foreach (range(1, 45) as $i) {
        $this->clock->advance('1 second');
        tltEntry($this->person->id, ['title' => "Consult {$i}", 'occurred_at' => $i <= 25 ? '2027-01-05 10:00:00.123456+00' : '2027-01-04 10:00:00+00']);
    }
    PeopleFixtures::web($this->user);
    $titles = [];
    $url = $this->url;
    for ($round = 0; $url !== null && $round < 5; $round++) {
        [$component, $props] = PeopleFixtures::page($url);
        $cursor = $props['entries']['meta']['next_cursor'];
        expect($cursor === null ? [] : VaultPagesContract::cursorMismatches($component, $cursor))->toBe([]);
        $titles = [...$titles, ...array_column($props['entries']['data'], 'title')];
        $url = $props['entries']['links']['next'];
    }

    expect($titles)->toHaveCount(45)->and(array_unique($titles))->toHaveCount(45)
        ->and(array_slice($titles, 0, 25))->toEqualCanonicalizing(array_map(fn (int $i): string => "Consult {$i}", range(1, 25)));
});

it('gives the app the same lines with the id of the paper', function (): void {
    $paper = VaultPapers::paper($this->person, 1, ['title' => 'Blood test', 'occurred_on' => '2027-01-05']);
    tltEntry($this->person->id, ['occurred_at' => '2027-01-04 10:00:00+00']);
    $headers = PeopleFixtures::app($this->user);

    foreach (['/api/v1/me/timeline', "/api/v1/profiles/{$this->person->id}/timeline"] as $url) {
        $answer = PeopleFixtures::api('GET', $url, [], $headers)->assertOk();
        expect($answer->json('data'))->toBe([
            ['kind' => 'report', 'title' => 'Blood test', 'occurred_on' => '2027-01-05', 'item_id' => $paper->id],
            ['kind' => 'consult', 'title' => 'Consult', 'occurred_on' => '2027-01-04', 'item_id' => null],
        ])->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store');
    }
});

it('costs the same number of queries for 2 lines and for 20', function (): void {
    PeopleFixtures::web($this->user);
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        PeopleFixtures::visit($this->url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    VaultPapers::paper($this->person);
    VaultPapers::paper($this->person);
    $count();
    $few = $count();
    foreach (range(1, 18) as $i) {
        VaultPapers::paper($this->person);
    }

    expect($count())->toBe($few);
});

it('puts a read by somebody else into the access log, with the person as its subject', function (string $kind, array $bases): void {
    [$viewer, $person] = VaultFixtures::visitor($kind);
    PeopleFixtures::web($viewer);

    PeopleFixtures::visit("/app/people/{$person->id}/vault/timeline")->assertOk();

    expect(DB::table('access_logs')->pluck('basis')->all())->toBe($bases)
        ->and(DB::table('access_logs')->where('subject_id', '<>', $person->id)->count())->toBe(0);
})->with([['own', []], ['family manager', ['acting_for']], ['caregiver with vault_all', ['acting_for']], ['adult with a family share', ['share']]]);
