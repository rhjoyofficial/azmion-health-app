<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;

uses(RefreshDatabase::class);

/*
 * The search of the office is a look-up of patients (plan-WP-08 decision 41): it is counted by the same limiter as the patient look-up
 * of the admin panel, in one count, or the list would be the way around that limit.
 */

beforeEach(function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = OfficeFixtures::confirmed($this->user, $this->person->id, CalendarFixtures::doctor(), '2027-01-17 09:00');
    app(SettingsService::class)->asSystem()->set('rate_limits.patient_lookup', [3, 60], SettingScope::global(), 'Test');
    $this->staff = OfficeFixtures::office();
    OfficeFixtures::signIn($this->staff);
    $this->search = fn (?string $word = null) => OfficeFixtures::visit(OfficeFixtures::LIST, [OfficeFixtures::SEARCH => $word ?? $this->booking->number]);
});

it('stops the search of one login at the limit of the patient look-up, and finds and logs nobody after it', function (): void {
    foreach (range(1, 3) as $ignored) {
        ($this->search)()->assertOk();
    }
    $answer = ($this->search)();

    $answer->assertStatus(429)->assertHeader('Content-Type', 'application/problem+json');
    expect($answer->json('code'))->toBe('too_many_attempts')
        ->and((string) $answer->getContent())->not->toContain($this->booking->number)
        ->and(OfficeFixtures::reads($this->staff))->toHaveCount(3);
});

it('counts a search that finds nobody and one that goes on, and leaves the day and the call list open', function (): void {
    ($this->search)('01700000000')->assertOk();
    ($this->search)('nonsense')->assertOk();
    OfficeFixtures::visit(OfficeFixtures::LIST.'?limit=1', [OfficeFixtures::SEARCH => $this->booking->number])->assertOk();

    ($this->search)()->assertStatus(429);
    OfficeFixtures::visit(OfficeFixtures::LIST)->assertOk();
    OfficeFixtures::visit(OfficeFixtures::LIST.'?filter[doctor_out]=1')->assertOk();
});

it('shares one count with the patient look-up, and gives a colleague a count of their own', function (): void {
    $both = OfficeFixtures::office(['OPS'], 'Karim Office');
    OfficeFixtures::signIn($both);
    foreach (range(1, 3) as $ignored) {
        OfficeFixtures::post('/admin/accounts/search', ['phone' => '01700000000', 'reason' => 'The caller asked for help'], '/admin/accounts')->assertStatus(303);
    }
    ($this->search)()->assertStatus(429);

    OfficeFixtures::signIn($this->staff);
    ($this->search)()->assertOk();
});

it('asks who the caller is before it counts', function (): void {
    OfficeFixtures::signIn(OfficeFixtures::office(['ML'], 'Mina Lead'));
    foreach (range(1, 5) as $ignored) {
        ($this->search)()->assertStatus(403);
    }
});
