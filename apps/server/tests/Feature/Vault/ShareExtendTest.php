<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Vault\Actions\Shares\ExtendShare;
use App\Modules\Vault\Actions\Shares\ShareEnd;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\PeopleFixtures;
use Tests\Support\ShareFixtures;
use Tests\Support\VaultFixtures;

/*
 * A longer share (plan-WP-18 decision 41): the old grant is stopped and the new one given in one transaction, on one moment of the
 * Clock. DoctorShares joins the two into one share only when the gap is at most 5 seconds.
 */

beforeEach(function (): void {
    $this->clock = ShareFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    [$this->doctor, $this->doctorId] = VaultFixtures::doctor();
    $this->item = VaultFixtures::item($this->person);
    $this->grant = VaultFixtures::shareWithDoctor($this->item, $this->doctorId, CarbonImmutable::now()->addHours(24));
    $this->begun = CarbonImmutable::now();
    $this->clock->advance('2 hours');
});

/** @param array<string, mixed> $end */
function setExtend(string $grant, array $end): TestResponse
{
    return ShareFixtures::app(test()->user, 'POST', '/profiles/'.test()->person->id."/shares/{$grant}/extend", $end);
}

it('gives a later end without a PIN, and the list shows one share from its first day', function (): void {
    ShareFixtures::send($this->user, 'post', ShareFixtures::url($this->person, "/{$this->grant}/extend"), ['hours' => 72])
        ->assertStatus(303)->assertRedirect(ShareFixtures::url($this->person));

    $live = ShareFixtures::live($this->person);
    expect($live)->toHaveCount(1)
        ->and($live[0]->id)->not->toBe($this->grant)
        ->and($live[0]->startedAt->equalTo($this->begun))->toBeTrue()
        ->and($live[0]->endsAt->equalTo(CarbonImmutable::now()->addHours(72)))->toBeTrue()
        ->and(ShareFixtures::ended($this->person))->toBe([])
        ->and(ShareFixtures::noticed('vault.share.received'))->toBe([$this->doctor->id])
        ->and(ShareFixtures::noticed('vault.share.started'))->toBe([$this->user->id])
        ->and(DB::table('audit_logs')->where('action', 'access_grant.revoked')->pluck('reason')->all())->toBe(['extended']);
    ShareFixtures::console($this->doctor, "/console/shared-records/{$this->person->id}/items/{$this->item->id}")->assertOk();
});

/*
 * The page sends the end it shows and no length (third walk, W1): what is stored is what the person has read, to the minute, however
 * long the request was on its way.
 */
it('stores the end the page has shown, also when the request arrives three minutes later', function (int $hours, string $late): void {
    $shown = CarbonImmutable::now()->addHours($hours)->startOfMinute();
    $this->clock->advance($late);

    ShareFixtures::send($this->user, 'post', ShareFixtures::url($this->person, "/{$this->grant}/extend"), ['ends_at' => $shown->format('Y-m-d\TH:i:s.v\Z')])
        ->assertStatus(303)->assertSessionHasNoErrors();

    expect(ShareFixtures::live($this->person)[0]->endsAt->equalTo($shown))->toBeTrue();
})->with([72, 168, 720])->with(['20 seconds', '3 minutes']);

it('holds the longest time for an end whose length the office has taken away meanwhile', function (): void {
    $settings = app(SettingsService::class)->asSystem();
    $extend = fn (int $hours): TestResponse => ShareFixtures::send($this->user, 'post', ShareFixtures::url($this->person, '/'.ShareFixtures::live($this->person)[0]->id.'/extend'),
        ['ends_at' => CarbonImmutable::now()->addHours($hours)->format('Y-m-d\TH:i:s\Z')]);
    $settings->set('vault.share_window_presets', [24, 72], SettingScope::global(), 'test of the settings');
    $settings->set('vault.share_custom_max_hours', 100, SettingScope::global(), 'test of the settings');

    $extend(168)->assertStatus(303)->assertSessionHasErrors('ends_at');
    expect(ShareFixtures::live($this->person)[0]->id)->toBe($this->grant);
    $extend(96)->assertStatus(303)->assertSessionHasNoErrors();
    expect(ShareFixtures::live($this->person)[0]->endsAt->equalTo(CarbonImmutable::now()->addHours(96)))->toBeTrue();
});

it('stops the old grant and gives the new one on one moment, however slow the server is', function (): void {
    // Every look at this clock costs six seconds.
    app()->instance(Clock::class, new class(CarbonImmutable::now()) implements Clock
    {
        public function __construct(private CarbonImmutable $at) {}

        public function now(): CarbonImmutable
        {
            return $this->at = $this->at->addSeconds(6);
        }
    });
    app()->forgetScopedInstances();

    app(ExtendShare::class)->handle($this->user, $this->person->id, $this->grant, ShareEnd::inHours(72));

    $old = DB::table('access_grants')->where('id', $this->grant)->first();
    $new = DB::table('access_grants')->where('person_id', $this->person->id)->whereNull('revoked_at')->sole();
    $live = ShareFixtures::live($this->person);
    expect($new->valid_from)->toBe($old?->revoked_at)
        ->and($live)->toHaveCount(1)
        ->and($live[0]->startedAt->equalTo($this->begun))->toBeTrue()
        ->and(ShareFixtures::ended($this->person))->toBe([]);
});

it('keeps the old grant when the new one cannot be written: both or neither', function (): void {
    DB::unprepared("CREATE OR REPLACE FUNCTION set_refuse() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'no new grant'; END \$\$;
        CREATE TRIGGER set_refuse BEFORE INSERT ON access_grants FOR EACH ROW EXECUTE FUNCTION set_refuse()");

    setExtend($this->grant, ['hours' => 72])->assertServerError();

    $live = ShareFixtures::live($this->person);
    expect($live)->toHaveCount(1)
        ->and($live[0]->id)->toBe($this->grant)
        ->and(ShareFixtures::noticed('vault.share.received'))->toBe([])
        ->and(DB::table('audit_logs')->where('action', 'access_grant.revoked')->count())->toBe(0);
});

it('answers the app with the share under its new id', function (): void {
    $row = setExtend($this->grant, ['ends_at' => '2027-01-20T06:00:00Z'])->assertOk()->json();

    expect($row['id'])->toBe(ShareFixtures::live($this->person)[0]->id)
        ->and($row['ends_at'])->toBe('2027-01-20T06:00:00+00:00')
        ->and($row)->not->toHaveKey('ended_at');
});

it('refuses an end that is not later than the one it has', function (array $end): void {
    setExtend($this->grant, $end)->assertStatus(422)->assertJsonPath('code', 'share_end_not_later');

    expect(ShareFixtures::live($this->person)[0]->id)->toBe($this->grant);
})->with(['earlier' => [['ends_at' => '2027-01-15T10:00:00Z']], 'the same' => [['ends_at' => '2027-01-16T06:00:00Z']]]);

it('refuses an end over the longest time, and one that is no end', function (): void {
    setExtend($this->grant, ['ends_at' => '2027-03-20T06:00:00Z'])->assertStatus(422)->assertJsonPath('code', 'share_end_refused');
    setExtend($this->grant, ['hours' => 5])->assertStatus(422);
    setExtend($this->grant, [])->assertStatus(422);
});

it('cuts a later end just over the longest time to it, and refuses one further away', function (): void {
    // It is 08:00: the longest time ends on 14 February at 08:00.
    setExtend($this->grant, ['ends_at' => '2027-02-14T08:05:01Z'])->assertStatus(422)->assertJsonPath('code', 'share_end_refused');
    setExtend($this->grant, ['ends_at' => '2027-02-14T08:05:00Z'])->assertOk()->assertJsonPath('ends_at', '2027-02-14T08:00:00+00:00');

    expect(ShareFixtures::live($this->person)[0]->endsAt->equalTo(CarbonImmutable::now()->addHours(720)))->toBeTrue();
});

it('does not bring back a share that is over, and knows only the shares of this person', function (): void {
    $this->clock->advance('22 hours');
    setExtend($this->grant, ['hours' => 72])->assertStatus(409)->assertJsonPath('code', 'share_ended');
    setExtend((string) Str::uuid7(), ['hours' => 72])->assertNotFound();

    [$stranger, $elsewhere] = PeopleFixtures::patient('Kamal Hossain');
    $theirs = VaultFixtures::shareWithDoctor(VaultFixtures::item($elsewhere, ['uploaded_by' => $stranger->id]), $this->doctorId);
    setExtend($theirs, ['hours' => 72])->assertNotFound();

    expect(ShareFixtures::live($this->person))->toBe([]);
});

/** Makes the share longer so many times, an hour apart, always under its newest id. */
function setLonger(int $times): void
{
    for ($i = 1; $i <= $times; $i++) {
        test()->clock->advance('1 hour');
        setExtend(ShareFixtures::live(test()->person)[0]->id, ['hours' => $i === 1 ? 72 : 168])->assertOk();
    }
}

it('stops the share from a page that is older than the extension: stop means over', function (int $times, string $surface): void {
    $paper = VaultFixtures::item($this->person);
    VaultFixtures::shareWithDoctor($paper, $this->doctorId, CarbonImmutable::now()->addDays(3));
    setLonger($times);
    $read = "/console/shared-records/{$this->person->id}/items/{$this->item->id}";
    ShareFixtures::console($this->doctor, $read)->assertOk();

    $stop = fn () => $surface === 'web'
        ? ShareFixtures::send($this->user, 'delete', ShareFixtures::url($this->person, "/{$this->grant}"))->assertStatus(303)->assertRedirect(ShareFixtures::url($this->person))
        : ShareFixtures::app($this->user, 'DELETE', "/profiles/{$this->person->id}/shares/{$this->grant}")->assertNoContent();
    $stop();

    ShareFixtures::console($this->doctor, $read)->assertNotFound();
    // The other paper of the same doctor stays, and a second tap does no harm.
    expect(array_map(fn ($share) => $share->itemId, ShareFixtures::live($this->person)))->toBe([$paper->id]);
    $stop();
    expect(ShareFixtures::live($this->person))->toHaveCount(1)
        ->and(DB::table('audit_logs')->where('action', 'access_grant.revoked')->where('reason', 'stopped')->count())->toBe(1);
})->with(['one extension' => 1, 'two in a row' => 2])->with(['web', 'app']);

it('does not extend from a page that is older than the extension: it says the end has changed, and to when', function (int $times, string $endsAt, string $shown): void {
    setLonger($times);
    $live = ShareFixtures::live($this->person)[0];

    $answer = setExtend($this->grant, ['hours' => 720])->assertStatus(409)->assertJsonPath('code', 'share_end_changed')->assertJsonPath('ends_at', $endsAt);
    expect($answer->json('title'))->toContain($shown);
    ShareFixtures::send($this->user, 'post', ShareFixtures::url($this->person, "/{$this->grant}/extend"), ['hours' => 720])
        ->assertStatus(303)->assertSessionHasErrors('form');
    expect((string) session('errors')->first('form'))->toContain($shown)
        ->and(ShareFixtures::live($this->person))->toEqual([$live]);
})->with([
    // The page shows Dhaka time, six hours ahead.
    'one extension' => [1, '2027-01-18T09:00:00+00:00', '18/01/2027 3:00 pm'],
    'two in a row' => [2, '2027-01-22T10:00:00+00:00', '22/01/2027 4:00 pm'],
]);

it('keeps the old ids of a share of somebody else unknown, and says "ended" when the longer share is over too', function (): void {
    [$stranger, $elsewhere] = PeopleFixtures::patient('Kamal Hossain');
    $theirs = VaultFixtures::shareWithDoctor(VaultFixtures::item($elsewhere, ['uploaded_by' => $stranger->id]), $this->doctorId);
    ShareFixtures::app($stranger, 'POST', "/profiles/{$elsewhere->id}/shares/{$theirs}/extend", ['hours' => 72])->assertOk();

    setExtend($theirs, ['hours' => 168])->assertNotFound();
    ShareFixtures::app($this->user, 'DELETE', "/profiles/{$this->person->id}/shares/{$theirs}")->assertNotFound();
    expect(ShareFixtures::live($elsewhere))->toHaveCount(1);

    setLonger(1);
    $this->clock->advance('4 days');
    setExtend($this->grant, ['hours' => 72])->assertStatus(409)->assertJsonPath('code', 'share_ended');
});

it('makes no share longer with a doctor who may not be chosen any more', function (): void {
    DB::table('doctors')->where('id', $this->doctorId)->update(['status' => 'suspended', 'is_bookable' => false]);

    // There is nothing to search on that page: the words say what stays (walk of 26 Dec, L5).
    setExtend($this->grant, ['hours' => 72])->assertStatus(422)->assertJsonPath('code', 'doctor_not_found')
        ->assertJsonPath('errors.form.0', __('vault_errors.doctor_not_found_reason.extend', [], 'en'));
    expect(__('vault_errors.doctor_not_found_reason.extend', [], 'en'))->not->toContain('Search')->toContain('stays');
});
