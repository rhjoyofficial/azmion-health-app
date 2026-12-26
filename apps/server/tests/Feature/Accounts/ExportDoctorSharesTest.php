<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Access\GrantAccess;
use App\Modules\Accounts\Actions\Access\RevokeAccess;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * The shares with doctors in a copy of the data (plan-WP-18, "Step 0: for the lead", point 3): one line for each live
 * share, with the doctor, the end date and the number of papers.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    $this->doctor = Doctor::factory()->create(['full_name' => 'Farhana Haque']);
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

function xdsShare(Doctor $doctor, string $for, ?User $by = null, ?Person $person = null): AccessGrant
{
    return app(GrantAccess::class)->handle($by ?? test()->user, ($person ?? test()->person)->id, 'doctor_share', 'doctor', $doctor->id, Scope::VaultItem,
        validUntil: test()->clock->now()->add($for), itemType: 'vault_item', itemId: strtolower((string) Str::uuid7()));
}

/** The lines about doctors on the page of the copy. @return list<string> */
function xdsLines(string $locale): array
{
    DB::table('persons')->where('id', test()->person->id)->update(['preferred_language' => $locale]);
    [, $job] = RightsFixtures::export(test()->user, test()->person);
    preg_match_all('/<dt>(.*?)<\/dt><dd>(.*?)<\/dd>/', RightsFixtures::zip((string) $job->file_id)['summary.html'], $lines, PREG_SET_ORDER);
    $label = $locale === 'bn' ? 'ডাক্তারের সাথে শেয়ার' : 'Shared with doctors';

    return array_values(array_map(fn (array $line): string => $line[2], array_filter($lines, fn (array $line): bool => $line[1] === $label)));
}

it('writes one line for each live share: the doctor, the end date and how many papers', function (string $locale, array $says): void {
    $other = Doctor::factory()->create(['full_name' => 'Anwar Hossain']);
    xdsShare($this->doctor, '7 days');
    xdsShare($this->doctor, '7 days');
    xdsShare($this->doctor, '1 day');
    xdsShare($other, '3 days');
    // A suspended doctor opens nothing, but the share stands until the person stops it.
    DB::table('doctors')->where('id', $other->id)->update(['status' => 'suspended', 'is_bookable' => false]);

    expect(xdsLines($locale))->toBe($says);
})->with([
    'english' => ['en', ['Farhana Haque · until · 2027-01-16 · papers · 1', 'Anwar Hossain · until · 2027-01-18 · papers · 1', 'Farhana Haque · until · 2027-01-22 · papers · 2']],
    'bangla' => ['bn', ['Farhana Haque · শেষ · 2027-01-16 · কাগজ · 1', 'Anwar Hossain · শেষ · 2027-01-18 · কাগজ · 1', 'Farhana Haque · শেষ · 2027-01-22 · কাগজ · 2']],
]);

it('writes no share that has ended, and none of another person', function (): void {
    [$adult, $stranger] = PeopleFixtures::patient('Other One');
    xdsShare($this->doctor, '7 days', $adult, $stranger);
    xdsShare($this->doctor, '1 hour');
    app(RevokeAccess::class)->handle($this->user, xdsShare($this->doctor, '7 days'));
    $this->clock->advance('2 hours');

    expect(xdsLines('en'))->toBe([]);
});

it('says what a share allows that is not of single papers', function (): void {
    foreach (['consults', 'vault_all'] as $scope) {
        AccessGrant::factory()->doctorShare()->create(['person_id' => $this->person->id, 'grantee_id' => $this->doctor->id, 'scope' => $scope, 'granted_by' => $this->user->id,
            'valid_from' => $this->clock->now(), 'valid_until' => $this->clock->now()->addDays(7)]);
    }

    expect(xdsLines('en'))->toBe(['Farhana Haque · until · 2027-01-22 · join consults · see all records']);
});

it('no longer says that shares with doctors are missing', function (string $locale): void {
    expect(__('accounts_export.value.not_in_copy', [], $locale))->toBe('accounts_export.value.not_in_copy');
})->with(['bn', 'en']);
