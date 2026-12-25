<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Models\User;
use App\Modules\Booking\Models\DangerSignCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RuleSetFixtures;

uses(RefreshDatabase::class);

/*
 * Who reaches the pages of group A (plan-WP-12 decision 2): the patient's side and nobody else. Everybody else, also somebody the
 * bookings are only shared with, gets the 404 of a person who does not exist.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->ask = fn (string $method, string $path, string $personId): TestResponse => $method === 'get'
        ? PeopleFixtures::visit("/app/people/{$personId}/{$path}")
        : PeopleFixtures::form('post', "/app/people/{$personId}/{$path}", [
            'version' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns), 'signs' => [RuleSetFixtures::activeEntryId(RuleSetKind::DangerSigns)], 'to' => 'left',
        ], '/app');
    // The path after the person, made for this viewer: their own emergency check for "left".
    $this->path = fn (string $route, User $viewer): string => match ($route) {
        'times' => "book/doctors/{$this->doctor}",
        'left' => 'danger-checks/'.DangerSignCheck::factory()->create([
            'person_id' => $this->person->id, 'checked_by_user_id' => $viewer->id, 'outcome' => 'emergency_shown', 'emergency_shown_at' => now(), 'continued_to' => null,
            'rule_set_id' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns),
        ])->id.'/left',
        default => $route,
    };
});

dataset('wp12a_a_routes', [
    'start' => ['get', 'book'],
    'emergency' => ['get', 'emergency'],
    'doctors' => ['get', 'book/doctors'],
    'times' => ['get', 'times'],
    'answer' => ['post', 'danger-checks'],
    'left' => ['post', 'left'],
]);

function wp12a_a_outsider(string $who): User
{
    $person = test()->person;
    if ($who === 'reader') {
        [$reader, $own] = PeopleFixtures::patient('Salma Khatun');
        PeopleFixtures::adult(PeopleFixtures::group($person), $own, manages: false);
        PeopleFixtures::share($person, $reader, ['bookings']);

        return $reader;
    }
    if ($who === 'stranger') {
        return PeopleFixtures::patient('Nobody To Them')[0];
    }
    $user = BookingFixtures::caregiver($person, $who === 'ended' ? ['bookings', 'act_for'] : ['profile', 'act_for', 'vault_all']);
    if ($who === 'ended') {
        DB::table('access_grants')->where('grantee_id', $user->id)->update(['revoked_at' => now()]);
    }

    return $user;
}

it('answers everybody who does not act for the person as if there were no such person', function (string $method, string $route, string $who): void {
    $viewer = wp12a_a_outsider($who);
    PeopleFixtures::web($viewer);
    $path = ($this->path)($route, $viewer);
    $before = DangerSignCheck::query()->count();
    $sent = function (string $personId) use ($method, $path): array {
        $answer = ($this->ask)($method, $path, $personId);

        return [$answer->status(), str_replace($personId, '<id>', (string) $answer->getContent())];
    };
    $refused = $sent($this->person->id);

    expect($refused[0])->toBe(404)
        ->and($refused)->toBe($sent((string) Str::uuid7()))
        ->and(DangerSignCheck::query()->count())->toBe($before)
        ->and(DangerSignCheck::query()->whereNotNull('continued_to')->count())->toBe(0);
})->with('wp12a_a_routes')->with(['stranger', 'for something else', 'ended', 'reader']);

it('opens for the person and for a caregiver with the scope', function (string $method, string $route): void {
    foreach ([$this->user, BookingFixtures::caregiver($this->person, ['bookings'])] as $viewer) {
        PeopleFixtures::web($viewer);
        expect(($this->ask)($method, ($this->path)($route, $viewer), $this->person->id)->status())->toBe($method === 'get' ? 200 : 303);
    }
})->with('wp12a_a_routes');

it('puts no sign, no list and no outcome into an address or the session', function (): void {
    $sign = RuleSetFixtures::activeEntryId(RuleSetKind::DangerSigns);
    PeopleFixtures::web($this->user);
    $answer = ($this->ask)('post', 'danger-checks', $this->person->id);
    $session = (string) json_encode(session()->all());

    expect($answer->headers->get('Location'))->toEndWith("/app/people/{$this->person->id}/emergency")
        ->and($session)->not->toContain($sign)->not->toContain('emergency_shown')->not->toContain('breathe')
        ->and((string) PeopleFixtures::visit("/app/people/{$this->person->id}/emergency")->getContent())->not->toContain($sign);
});
