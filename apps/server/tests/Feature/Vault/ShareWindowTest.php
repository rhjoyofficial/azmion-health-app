<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\ShareFixtures;
use Tests\Support\VaultFixtures;

/*
 * The time of a share (plan-WP-18 decisions 39 and 43): which ends may be chosen, and that a doctor sees the paper from the first
 * moment to the last and not one second longer, asked of the Clock on every request.
 */

beforeEach(function (): void {
    $this->clock = ShareFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    [$this->doctor, $this->doctorId] = VaultFixtures::doctor();
    $this->item = ShareFixtures::pictured($this->person, $this->user);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** @param array<string, mixed> $end */
function swtShare(array $end): TestResponse
{
    return ShareFixtures::app(test()->user, 'POST', '/me/shares', ['item_ids' => [test()->item->id], 'doctor_id' => test()->doctorId, ...$end]);
}

it('is open to the doctor until the last moment and not in it, in the list, the paper and an open picture', function (): void {
    ShareFixtures::share($this->user, $this->person, [$this->item->id], $this->doctorId)->assertStatus(303);
    $list = "/console/shared-records/{$this->person->id}";
    $page = "{$list}/items/{$this->item->id}";

    $this->clock->advance('24 hours');
    $this->clock->set(CarbonImmutable::now()->subSecond());
    $picture = ShareFixtures::consoleProps($this->doctor, $page)['pages'][0]['url'];
    ShareFixtures::console($this->doctor, $list)->assertOk();
    ShareFixtures::console($this->doctor, $picture)->assertOk();

    // The link itself would live for some minutes more.
    $this->clock->advance('1 second');
    foreach ([$page, $list, $picture] as $address) {
        ShareFixtures::console($this->doctor, $address)->assertNotFound();
    }
    expect(ShareFixtures::consoleProps($this->doctor, '/console/shared-records')['people']['data'])->toBe([]);
    ShareFixtures::doctorApp($this->doctor, "/{$this->person->id}/items")->assertNotFound();
    ShareFixtures::doctorApp($this->doctor, "/{$this->person->id}/items/{$this->item->id}")->assertNotFound();
});

it('takes each offered window, from now on', function (int $hours): void {
    swtShare(['hours' => $hours])->assertCreated();

    expect(ShareFixtures::live($this->person)[0]->endsAt->equalTo(CarbonImmutable::now()->addHours($hours)))->toBeTrue();
})->with([24, 72, 168, 720]);

it('stores the end the question of the page has named, also when the request arrives three minutes later', function (string $shown): void {
    $this->clock->advance('3 minutes');
    ShareFixtures::share($this->user, $this->person, [$this->item->id], $this->doctorId, ['ends_at' => $shown])->assertStatus(303)->assertSessionHasNoErrors();

    expect(ShareFixtures::live($this->person)[0]->endsAt->equalTo(CarbonImmutable::parse($shown)))->toBeTrue();
})->with([
    '24 hours' => ['2027-01-16T06:00:00.000Z'], '3 days' => ['2027-01-18T06:00:00.000Z'], '7 days' => ['2027-01-22T06:00:00.000Z'],
    '30 days' => ['2027-02-14T06:00:00.000Z'], 'an own day' => ['2027-01-20T17:59:00.000Z'],
]);

it('takes an own end between one hour and the longest time, with the time zone it was sent in', function (): void {
    // 13:30 in Dhaka is 07:30 UTC, an hour and a half from now.
    swtShare(['ends_at' => '2027-01-15T13:30:00+06:00'])->assertCreated()->assertJsonPath('data.0.ends_at', '2027-01-15T07:30:00+00:00');
    swtShare(['ends_at' => CarbonImmutable::now()->addHours(720)->format('Y-m-d\TH:i:s.v\Z')])->assertCreated();

    expect(ShareFixtures::live($this->person)[0]->endsAt->equalTo(CarbonImmutable::now()->addHours(720)))->toBeTrue();
});

/*
 * The page sends the end the person has read, by the clock of the phone, and that clock may run a little ahead or behind.
 */
it('forgives a phone clock that runs ahead: an end just over the longest time is cut to it, never stored longer', function (string $endsAt): void {
    swtShare(['ends_at' => $endsAt])->assertCreated()->assertJsonPath('data.0.ends_at', '2027-02-14T06:00:00+00:00');

    expect(ShareFixtures::live($this->person)[0]->endsAt->equalTo(CarbonImmutable::now()->addHours(720)))->toBeTrue();
})->with(['one second over' => ['2027-02-14T06:00:01Z'], 'five minutes over' => ['2027-02-14T06:05:00Z']]);

it('forgives a phone clock that runs behind: an end less than a minute short of an hour is taken as it is', function (): void {
    swtShare(['ends_at' => '2027-01-15T06:59:01Z'])->assertCreated()->assertJsonPath('data.0.ends_at', '2027-01-15T06:59:01+00:00');
});

it('refuses every other end, with words, and gives nothing', function (array $end, string $field): void {
    swtShare($end)->assertStatus(422)->assertJsonStructure(['errors' => [$field]]);
    $web = ShareFixtures::share($this->user, $this->person, [$this->item->id], $this->doctorId, $end)->assertStatus(303);

    expect(PeopleFixtures::errors($web)[$field] ?? '')->not->toBe('')->not->toContain('vault_')
        ->and(ShareFixtures::live($this->person))->toBe([]);
})->with([
    'none' => [[], 'ends_at'],
    'both' => [['hours' => 24, 'ends_at' => '2027-01-17T06:00:00Z'], 'ends_at'],
    'a window that is not offered' => [['hours' => 25], 'hours'],
    'a window in words' => [['hours' => 'day'], 'hours'],
    'a minute less than an hour' => [['ends_at' => '2027-01-15T06:59:00Z'], 'ends_at'],
    'in the past' => [['ends_at' => '2027-01-14T06:00:00Z'], 'ends_at'],
    'more than five minutes over the longest time' => [['ends_at' => '2027-02-14T06:05:01Z'], 'ends_at'],
    'without a time zone' => [['ends_at' => '2027-01-17T06:00:00'], 'ends_at'],
    'a day that does not exist' => [['ends_at' => '2027-02-30T06:00:00Z'], 'ends_at'],
    'a word' => [['ends_at' => 'tomorrow'], 'ends_at'],
    'a list' => [['ends_at' => ['2027-01-17T06:00:00Z']], 'ends_at'],
]);

it('follows the settings: other windows, another longest time, another number of papers', function (): void {
    $settings = app(SettingsService::class)->asSystem();
    foreach (['vault.share_window_presets' => [1, 48], 'vault.share_custom_max_hours' => 100, 'vault.share_max_items' => 1] as $key => $value) {
        $settings->set($key, $value, SettingScope::global(), 'test of the settings');
    }

    // The shortest window is as long as the shortest own end: it is never refused for the moment that has passed since.
    swtShare(['hours' => 1])->assertCreated();
    swtShare(['hours' => 24])->assertStatus(422);
    swtShare(['ends_at' => CarbonImmutable::now()->addHours(101)->format('Y-m-d\TH:i:s\Z')])->assertStatus(422)->assertJsonPath('hours', 100);

    [, $form] = ShareFixtures::page($this->user, ShareFixtures::url($this->person, '/new'));
    expect($form['shareWindow'])->toBe(['presetHours' => [1, 48], 'maxHours' => 100])->and($form['maxItems'])->toBe(1);
});
