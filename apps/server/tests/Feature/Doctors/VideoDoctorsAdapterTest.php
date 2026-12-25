<?php

declare(strict_types=1);

use App\Core\Directory\DoctorIdentityCheck;
use App\Core\Directory\VideoDoctors;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorIdentityAdapter;
use App\Modules\Doctors\Support\ListedDoctors;
use App\Modules\Doctors\Support\VideoDoctorsAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\VideoFixtures;

/*
 * What the Doctors module answers the health videos (plan-WP-23 decisions 15 and 19): who is shown now, by the rule of the public
 * doctor list itself, how a doctor is named, and whether a member of staff is that doctor.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor(['title' => 'Dr.']);
    DB::table('doctors')->where('id', $this->doctor->id)->update(['credentials_valid_until' => '2027-01-15']);
    $this->doctors = app(VideoDoctors::class);
    $this->shown = function (): bool {
        [$sql, $values] = app(VideoDoctors::class)->visible();

        return DB::table('doctors as d')->whereRaw($sql, $values)->where('d.id', $this->doctor->id)->exists();
    };
});

it('is bound', function (): void {
    expect($this->doctors)->toBeInstanceOf(VideoDoctorsAdapter::class)->and(app(DoctorIdentityCheck::class))->toBeInstanceOf(DoctorIdentityAdapter::class);
});

it('shows a doctor by the rule of the public list and says the same with the name', function (Closure $change, bool $isShown): void {
    $change($this->doctor);

    expect(($this->shown)())->toBe($isShown)
        ->and($this->doctors->visible())->toBe(app(ListedDoctors::class)->rule())
        ->and($this->doctors->named([$this->doctor->id], 'en')[$this->doctor->id]->isListed)->toBe($isShown);
})->with([
    'may be booked, on the last day of the registration' => [fn () => null, true],
    'may not be booked' => [fn ($doctor) => DB::table('doctors')->where('id', $doctor->id)->update(['is_bookable' => false]), false],
    'the day after the registration' => [fn () => app(Clock::class)->advance('1 day'), false],
    'the login is locked' => [fn ($doctor) => DB::table('users')->where('id', $doctor->user_id)->update(['status' => 'locked']), false],
]);

it('names a page of doctors in one read, title and name apart, and leaves an unknown id out', function (): void {
    $other = VideoFixtures::doctor(['title' => null]);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $named = $this->doctors->named([$this->doctor->id, $other->id, $this->doctor->id, (string) Str::uuid()], 'bn');
    $asked = count(DB::getQueryLog());
    DB::disableQueryLog();

    $first = $named[$this->doctor->id];
    expect($asked)->toBe(1)->and(array_keys($named))->toEqualCanonicalizing([$this->doctor->id, $other->id])
        ->and($first->title)->toBe('Dr.')->and($first->name)->toBe($this->doctor->full_name)->and($first->bmdcNumber)->toBe($this->doctor->bmdc_number)
        ->and($first->registeredUntil?->toDateString())->toBe('2027-01-15')
        ->and($named[$other->id]->title)->toBeNull()
        ->and($this->doctors->named([], 'en'))->toBe([]);
});

it('gives a photo only while the public address answers', function (): void {
    $photo = VideoFixtures::file('image/jpeg');
    DB::table('doctors')->where('id', $this->doctor->id)->update(['photo_file_id' => $photo]);
    expect($this->doctors->named([$this->doctor->id], 'en')[$this->doctor->id]->photoSmallUrl)->toBe("/doctor-media/{$photo}/small");

    DB::table('doctors')->where('id', $this->doctor->id)->update(['is_bookable' => false]);
    expect($this->doctors->named([$this->doctor->id], 'en')[$this->doctor->id]->photoSmallUrl)->toBeNull();
});

it('takes a member of staff for the doctor by the login and the BMDC number', function (): void {
    $check = app(DoctorIdentityCheck::class);
    $doctor = VideoFixtures::doctor(['bmdc_number' => 'A-54321']);

    expect($check->isSelf(User::query()->findOrFail($doctor->user_id), $doctor->id))->toBeTrue()
        ->and($check->isSelf(AccessFixtures::staff(['ML'], 'Same Number', bmdc: 'A-54321'), $doctor->id))->toBeTrue()
        ->and($check->isSelf(AccessFixtures::staff(['ML'], 'Another'), $doctor->id))->toBeFalse();
});
