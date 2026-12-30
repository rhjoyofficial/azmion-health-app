<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 30 after review RW8D1 (M1, L3, L6, L7): what summary.html and data.json say about others, and that a
 * word somebody typed is never taken for a word of the export.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

/** A dependant whose page is in English, with two managers. @return array{0: App\Models\User, 1: App\Models\User, 2: App\Modules\Accounts\Models\FamilyGroup, 3: Person} */
function xwdFamily(): array
{
    [$first, , $group, $child] = RightsFixtures::family();
    [$second, $own] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $own);
    DB::table('persons')->where('id', $child->id)->update(['preferred_language' => 'en']);

    return [$first, $second, $group, $child];
}

/** A consent about $person that $giver gave. */
function xwdConsent(Person $person, string $giver): void
{
    $row = (array) DB::table('consent_records')->first();
    $row = array_diff_key($row, array_flip(['hash', 'prev_hash', 'seq']));
    DB::table('consent_records')->insert([...$row, 'id' => (string) Str::uuid7(), 'person_id' => $person->id, 'given_by_user_id' => $giver]);
}

/** @return array{0: string, 1: list<string>} the whole export as one text, and the lines of its page */
function xwdExport(User $user, Person $person): array
{
    [, $job] = RightsFixtures::export($user, $person);
    expect($job->status)->toBe('ready');
    $zip = RightsFixtures::zip((string) $job->file_id);
    preg_match_all('/<dt>(.*?)<\/dt><dd>(.*?)<\/dd>/', $zip['summary.html'], $lines, PREG_SET_ORDER);

    return [implode("\n", $zip), array_map(fn (array $line): string => $line[1].': '.$line[2], $lines)];
}

it('does not name a caregiver who ended the link as the giver of a consent', function (): void {
    [, $second, , $child] = xwdFamily();
    $caregiver = RightsFixtures::caregiver($child, 'Former Carer');
    $link = CaregiverLink::query()->where('caregiver_user_id', $caregiver->id)->sole();
    PeopleFixtures::web($caregiver, stepUp: true);
    PeopleFixtures::form('delete', "/app/caregiver-links/{$link->id}", [], '/app/caregivers')->assertStatus(303);
    xwdConsent($child, $caregiver->id);

    [$all, $lines] = xwdExport($second, $child);

    expect($all)->not->toContain('Former Carer')
        ->and(implode("\n", $lines))->toContain('by · a former member');
});

it('names the giver of a consent only when it is the person, or somebody who manages or cares for them today', function (string $who, string $says): void {
    [$first, $second, $group, $child] = xwdFamily();
    [$left] = PeopleFixtures::patient('Gone Uncle');
    [$plain, $plainOwn] = PeopleFixtures::patient('Plain Adult');
    PeopleFixtures::adult($group, $plainOwn, manages: false);
    $past = RightsFixtures::caregiver($child, 'Past Carer');
    DB::table('caregiver_links')->where('caregiver_user_id', $past->id)->update(['accepted_at' => '2027-01-05 06:00:00+00', 'valid_until' => '2027-01-12 06:00:00+00']);
    $giver = match ($who) {
        'a live manager' => $first->id,
        'a live caregiver' => RightsFixtures::caregiver($child, 'Nasrin Akter')->id,
        'an adult who left' => $left->id,
        'an adult who may not manage' => $plain->id,
        'a caregiver past the last day' => $past->id,
    };
    xwdConsent($child, $giver);

    [$all, $lines] = xwdExport($second, $child);

    $consents = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'Consent: ')));
    expect(implode("\n", $consents))->toContain("by · {$says}");
    if ($says === 'a former member') {
        expect(implode("\n", $consents))->not->toContain('Gone Uncle')->not->toContain('Plain Adult')->not->toContain('Past Carer')
            ->and($who === 'an adult who left' ? $all : '')->not->toContain('Gone Uncle');
    }
})->with([
    ['a live manager', 'Karim Ali'], ['a live caregiver', 'Nasrin Akter'], ['an adult who left', 'a former member'],
    ['an adult who may not manage', 'a former member'], ['a caregiver past the last day', 'a former member'],
]);

it('says "me" for what the person gave, and names the managers a removed dependant was taken from', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    DB::table('persons')->where('id', $person->id)->update(['preferred_language' => 'en']);
    [, $own] = xwdExport($user, $person);
    [$first, , $group, $child] = xwdFamily();
    xwdConsent($child, $first->id);
    RightsFixtures::remove($first, $group, $child);

    [, $removed] = xwdExport($first, $child);

    expect(implode("\n", $own))->toContain('by · me')->not->toContain('a former member')
        ->and(implode("\n", $removed))->toContain('by · Karim Ali');
});

it('keeps two people of one name apart under "Shared with"', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    DB::table('persons')->where('id', $person->id)->update(['preferred_language' => 'en']);
    foreach (['profile', 'vault_all'] as $scope) {
        [$to] = PeopleFixtures::patient('Same Name');
        PeopleFixtures::share($person, $to, [$scope]);
    }

    [, $lines] = xwdExport($user, $person);

    $shares = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'Shared with: ')));
    sort($shares);
    expect($shares)->toBe(['Shared with: Same Name · see all records', 'Shared with: Same Name · see the profile']);
});

it('names each live share with a doctor, and none that ended', function (bool $shared): void {
    [$user, $person] = PeopleFixtures::patient();
    DB::table('persons')->where('id', $person->id)->update(['preferred_language' => 'en']);
    $grant = ['person_id' => $person->id, 'grantee_type' => 'doctor', 'grantee_id' => (string) Str::uuid7(), 'scope' => 'consults', 'source' => 'doctor_share', 'granted_by' => $user->id, 'valid_from' => $this->clock->now()->subHour(), 'valid_until' => $this->clock->now()->addDays(6)];
    // One that ended is no share any more.
    AccessGrant::factory()->create([...$grant, 'scope' => 'profile', 'revoked_at' => $this->clock->now()]);
    if ($shared) {
        AccessGrant::factory()->create($grant);
        AccessGrant::factory()->create([...$grant, 'grantee_id' => (string) Str::uuid7()]);
    }

    [, $lines] = xwdExport($user, $person);

    expect(array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'Shared with doctors'))))
        ->toBe($shared ? array_fill(0, 2, 'Shared with doctors: until · 2027-01-21 · join consults') : []);
})->with(['with a share' => [true], 'without one' => [false]]);

it('writes a typed word as it was typed, also when it looks like a word of the export', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    DB::table('persons')->where('id', $person->id)->update(['preferred_language' => 'en', 'display_name' => '@sex.female']);
    PersonAllergy::factory()->create(['person_id' => $person->id, 'recorded_by' => $user->id, 'substance' => '@me']);

    [$all, $lines] = xwdExport($user, $person);

    $allergy = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'Allergy: ')));
    expect($lines)->toContain('Name: @sex.female')
        ->and($allergy)->toHaveCount(1)
        ->and($allergy[0])->toStartWith('Allergy: @me · ')
        ->and($all)->not->toContain('value.');
});

it('tells every manager of the dependant that the copy is ready, and nobody who may not take it', function (): void {
    [$first, $second, $group, $child] = xwdFamily();
    [$plain, $plainOwn] = PeopleFixtures::patient('Plain Adult');
    PeopleFixtures::adult($group, $plainOwn, manages: false);
    $caregiver = RightsFixtures::caregiver($child);
    [$locked, $lockedOwn] = PeopleFixtures::patient('Locked One');
    PeopleFixtures::adult($group, $lockedOwn);
    $locked->forceFill(['status' => 'locked'])->save();

    RightsFixtures::export($first, $child);

    expect(array_map(fn (User $user): int => AccessFixtures::notices($user, 'accounts.export_ready'), [$first, $second, $plain, $caregiver, $locked]))->toBe([1, 1, 0, 0, 0]);
});
