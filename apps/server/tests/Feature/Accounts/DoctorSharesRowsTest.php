<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\Access\GrantAccess;
use App\Modules\Accounts\Actions\Access\RevokeAccess;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;

/*
 * What a row of "My shares" says about the doctor, and in which order the live rows stand (plan-WP-18 decision 41; privacy
 * review 18a, L2): two doctors of one name must be told apart, or a person stops the wrong share.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    $this->shares = app(DoctorShares::class);
});

function dsrShare(Doctor $doctor, string $for): AccessGrant
{
    return app(GrantAccess::class)->handle(test()->user, test()->person->id, 'doctor_share', 'doctor', $doctor->id, Scope::VaultItem,
        validUntil: test()->clock->now()->add($for), itemType: 'vault_item', itemId: strtolower((string) Str::uuid7()));
}

/** @param list<DoctorShare> $shares @return list<array{string|null, string|null, string|null}> */
function dsrDoctors(array $shares): array
{
    return array_map(fn (DoctorShare $share): array => [$share->doctorTitle, $share->doctorName, $share->doctorNumber], $shares);
}

it('tells two doctors of one name apart by the title and the register number, live and ended', function (): void {
    $first = Doctor::factory()->create(['full_name' => 'Anwar Hossain', 'title' => 'Prof. Dr.', 'bmdc_number' => 'SAMPLE-1001']);
    $second = Doctor::factory()->create(['full_name' => 'Anwar Hossain', 'title' => null, 'bmdc_number' => 'SAMPLE-1002']);
    dsrShare($first, '1 day');
    $stopped = dsrShare($second, '2 days');

    expect(dsrDoctors($this->shares->live($this->person->id)))->toBe([['Prof. Dr.', 'Anwar Hossain', 'SAMPLE-1001'], [null, 'Anwar Hossain', 'SAMPLE-1002']]);

    app(RevokeAccess::class)->handle($this->user, $stopped);
    expect(dsrDoctors($this->shares->ended($this->person->id)))->toBe([[null, 'Anwar Hossain', 'SAMPLE-1002']]);
});

it('knows nothing of a doctor who is gone, and the row stays, so the share can be stopped', function (): void {
    $grant = AccessGrant::factory()->doctorShare()->create(['person_id' => $this->person->id, 'grantee_id' => (string) Str::uuid(), 'granted_by' => $this->user->id,
        'valid_from' => $this->clock->now(), 'valid_until' => $this->clock->now()->addDay()]);

    $live = $this->shares->live($this->person->id);
    expect(dsrDoctors($live))->toBe([[null, null, null]])
        ->and($live[0]->id)->toBe($grant->id);
});

it('lists the live shares by the soonest end, then the name, then the id', function (): void {
    $anwar = Doctor::factory()->create(['full_name' => 'Anwar Hossain']);
    $zara = Doctor::factory()->create(['full_name' => 'Zara Karim']);
    $late = dsrShare($anwar, '5 days');
    $zaraSoon = dsrShare($zara, '2 days');
    $anwarSoon = collect([dsrShare($anwar, '2 days'), dsrShare($anwar, '2 days')])->pluck('id')->sort()->values()->all();

    expect(array_map(fn (DoctorShare $share): string => $share->id, $this->shares->live($this->person->id)))->toBe([...$anwarSoon, $zaraSoon->id, $late->id]);
});
