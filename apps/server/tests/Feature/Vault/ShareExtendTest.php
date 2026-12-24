<?php

declare(strict_types=1);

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

it('makes no share longer with a doctor who may not be chosen any more', function (): void {
    DB::table('doctors')->where('id', $this->doctorId)->update(['status' => 'suspended', 'is_bookable' => false]);

    setExtend($this->grant, ['hours' => 72])->assertStatus(422)->assertJsonPath('code', 'doctor_not_found');
});
