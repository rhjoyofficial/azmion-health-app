<?php

declare(strict_types=1);

use App\Core\Directory\DoctorCard;
use App\Core\Directory\DoctorFilters;
use App\Core\Directory\DoctorPage;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Core\Time\TestClock;
use App\Modules\Doctors\Models\Department;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\DoctorDirectoryAdapter;
use Illuminate\Support\Facades\DB;
use Tests\Support\DatabaseDoctorWorld;
use Tests\Support\DoctorDirectoryContract;
use Tests\Support\FeeFixtures;

/*
 * What the website reads of doctors (plan-WP-11 decision 48): the contract of WP-10 against the adapter, then what only rows
 * can show: whose fee, which free time, which language, and that nothing private can come along.
 */

DoctorDirectoryContract::run('the adapter', fn (): DatabaseDoctorWorld => new DatabaseDoctorWorld);

beforeEach(function (): void {
    $this->clock = TestClock::install(DoctorDirectoryContract::NOW);
    $this->world = new DatabaseDoctorWorld;
    $this->list = fn (DoctorFilters $filters = new DoctorFilters, string $locale = 'en'): DoctorPage => $this->world->directory()->list($filters, $locale, null, 48);
    $this->names = fn (DoctorFilters $filters): array => array_map(fn (DoctorCard $card): string => $card->name, ($this->list)($filters)->items);
});

it('gives the texts in the language of the page, the bio in the other one when there is no such text', function (): void {
    $department = Department::factory()->create();
    $heart = Speciality::factory()->create(['department_id' => $department->id, 'name_en' => 'Heart', 'name_bn' => 'হৃদরোগ', 'sort' => 2]);
    $skin = Speciality::factory()->create(['department_id' => $department->id, 'name_en' => 'Skin', 'name_bn' => 'চর্মরোগ', 'sort' => 1]);
    $off = Speciality::factory()->create(['department_id' => $department->id, 'is_active' => false]);
    $doctor = $this->world->doctor(['bio_en' => 'Ten years in Barguna', 'bio_bn' => '  '], null, $heart);
    FeeFixtures::practises($doctor, $skin);
    FeeFixtures::practises($doctor, $off);
    DoctorQualification::factory()->create(['doctor_id' => $doctor->id, 'degree' => 'FCPS', 'institute' => null, 'year' => null, 'sort' => 2]);
    DoctorQualification::factory()->create(['doctor_id' => $doctor->id, 'degree' => 'MBBS', 'institute' => 'DMC', 'year' => 2010, 'sort' => 1]);
    $bn = $this->world->directory()->find($doctor->id, 'bn');
    $en = $this->world->directory()->find($doctor->id, 'en');

    expect([$bn->card->specialities, $en->card->specialities])->toBe([['হৃদরোগ', 'চর্মরোগ'], ['Heart', 'Skin']]) // the primary one first, none that is off
        ->and([$bn->bio, $en->bio])->toBe(['Ten years in Barguna', 'Ten years in Barguna'])
        ->and($en->card->qualificationLine)->toBe('MBBS, FCPS')
        ->and($en->qualifications)->toBe([['degree' => 'MBBS', 'institute' => 'DMC', 'year' => 2010], ['degree' => 'FCPS', 'institute' => null, 'year' => null]]);
});

describe('the fees', function (): void {
    it('are those in force now: the own one, else the one of the speciality; a waiting one and a past one are not there', function (): void {
        $speciality = Speciality::factory()->create(['name_en' => 'Heart']);
        $doctor = $this->world->doctor([], null, $speciality);
        FeeFixtures::price($speciality->id, 500);
        FeeFixtures::price($speciality->id, 400, values: ['mode' => 'audio']);
        FeeFixtures::price($speciality->id, 100, values: ['booking_kind' => 'follow_up']);
        FeeFixtures::price($speciality->id, 900, $doctor->id, '2027-01-01 00:00:00+00', ['valid_to' => '2027-02-01 00:00:00+00']);
        FeeFixtures::price($speciality->id, 50, $doctor->id, '2027-02-01 00:00:00+00');
        FeeFixtures::price($speciality->id, 60, $doctor->id, '2026-01-01 00:00:00+00', ['mode' => 'audio', 'valid_to' => '2026-06-01 00:00:00+00']);
        FeeFixtures::price($speciality->id, 70, $this->world->doctor([], null, $speciality)->id);
        $profile = $this->world->directory()->find($doctor->id, 'en');

        expect(array_map(fn ($fee): array => array_values($fee->toArray()), $profile->fees))
            ->toBe([['Heart', 'scheduled', 'video', 900], ['Heart', 'scheduled', 'audio', 400], ['Heart', 'follow_up', 'video', 100]])
            ->and($profile->card->feeFromTaka)->toBe(400); // the lowest scheduled one, over the modes
    });

    it('count over every active speciality of the doctor, and none is null', function (): void {
        $doctor = $this->world->doctor(['full_name' => 'Aleya']);
        FeeFixtures::practises($doctor, $second = Speciality::factory()->create());
        FeeFixtures::practises($doctor, $off = Speciality::factory()->create(['is_active' => false]));
        expect(($this->list)()->items[0]->feeFromTaka)->toBeNull();
        FeeFixtures::price($off->id, 60);
        expect(($this->list)()->items[0]->feeFromTaka)->toBeNull();
        FeeFixtures::price($second->id, 300);
        expect(($this->list)()->items[0]->feeFromTaka)->toBe(300);
    });

    it('filter by what the card shows', function (): void {
        foreach (['Aleya' => 300, 'Bimal' => 500, 'Chitra' => null] as $name => $taka) {
            $doctor = $this->world->doctor(['full_name' => $name], null, $speciality = Speciality::factory()->create());
            if ($taka !== null) {
                FeeFixtures::price($speciality->id, 700);
                FeeFixtures::price($speciality->id, $taka, $doctor->id);
            }
        }
        expect(($this->names)(new DoctorFilters(feeMinTaka: 300, feeMaxTaka: 499)))->toBe(['Aleya'])
            ->and(($this->names)(new DoctorFilters(feeMinTaka: 301)))->toBe(['Bimal'])
            ->and(($this->names)(new DoctorFilters(feeMaxTaka: 700)))->toBe(['Aleya', 'Bimal']);
    });
});

describe('the next free time', function (): void {
    it('is the first open one that can still be booked now, to the last day that can be booked', function (string $status, string $at, ?string $shown): void {
        app(SettingsService::class)->asSystem()->set('booking.max_days_ahead', 10, SettingScope::global(), 'Test');
        app(SettingsService::class)->asSystem()->set('booking.hold_minutes', 10, SettingScope::global(), 'Test');
        $doctor = $this->world->doctor();
        DatabaseDoctorWorld::free($doctor, $at, status: $status);

        expect(($this->list)()->items[0]->nextFreeAt?->format('Y-m-d H:i'))->toBe($shown);
    })->with([
        // A time begins after the hold of whoever takes it now, as on the page of the times (FreeSlots::earliestStart).
        'right now' => ['open', '2027-01-15 06:00', null], 'at the end of a hold taken now' => ['open', '2027-01-15 06:10', null],
        'the minute after it' => ['open', '2027-01-15 06:11', '2027-01-15 06:11'],
        'blocked' => ['blocked', '2027-01-16 06:00', null], 'taken back' => ['void', '2027-01-16 06:00', null],
        // 25 January is the tenth day from today in Dhaka; it ends at 18:00 UTC.
        'the last half hour' => ['open', '2027-01-25 17:30', '2027-01-25 17:30'], 'the day after it' => ['open', '2027-01-25 18:00', null],
    ]);

    it('with a day asked is the first one on or after that day, and only doctors who have one are there', function (): void {
        $both = $this->world->doctor(['full_name' => 'Aleya'], DoctorDirectoryContract::at('+1 hour'));
        DatabaseDoctorWorld::free($both, '2027-01-20 03:00');
        $this->world->doctor(['full_name' => 'Bimal'], DoctorDirectoryContract::at('+2 hours'));
        $this->world->doctor(['full_name' => 'Chitra'], DhakaTime::dayStart('2027-01-18'));
        $this->world->doctor(['full_name' => 'Dipa']);
        $page = ($this->list)(new DoctorFilters(availableFrom: DhakaTime::dayStart('2027-01-18')));

        expect(array_map(fn (DoctorCard $card): array => [$card->name, $card->nextFreeAt?->format('Y-m-d H:i')], $page->items))
            ->toBe([['Chitra', '2027-01-17 18:00'], ['Aleya', '2027-01-20 03:00']])
            // Beyond the last day: an empty page, never a mistake. Today: the rest of today.
            ->and(($this->names)(new DoctorFilters(availableFrom: DhakaTime::dayStart('2029-01-01'))))->toBe([])
            ->and(($this->names)(new DoctorFilters(availableFrom: DhakaTime::dayStart('2027-01-15'))))->toBe(['Aleya', 'Bimal', 'Chitra']);
    });
});

it('finds by any active speciality and by a language', function (): void {
    $heart = Speciality::factory()->create(['slug' => 'heart']);
    $first = $this->world->doctor(['full_name' => 'Aleya', 'languages' => ['bn', 'en']], null, $heart);
    $second = $this->world->doctor(['full_name' => 'Bimal', 'languages' => ['bn']]);
    FeeFixtures::practises($second, $heart);
    $this->world->doctor(['full_name' => 'Chitra', 'languages' => ['bn', 'hi']]);

    expect(($this->names)(new DoctorFilters(speciality: 'heart')))->toBe(['Aleya', 'Bimal'])
        ->and(($this->names)(new DoctorFilters(speciality: 'heart', language: 'en')))->toBe(['Aleya'])
        ->and(($this->names)(new DoctorFilters(language: 'hi')))->toBe(['Chitra'])
        ->and(($this->names)(new DoctorFilters(sex: 'other')))->toBe([])
        ->and($this->world->directory()->options('en')->languages)->toBe(['bn', 'en', 'hi']);
    DB::table('specialities')->where('id', $heart->id)->update(['is_active' => false]);
    expect(($this->names)(new DoctorFilters(speciality: 'heart')))->toBe([])
        ->and(array_column($this->world->directory()->options('en')->specialities, 'slug'))->not->toContain('heart');
});

it('answers the first page when everybody before a backward place is gone, and an empty page at the end', function (): void {
    foreach (['Aleya', 'Bimal', 'Chitra'] as $name) {
        $ids[$name] = $this->world->publicDoctor($name, null);
    }
    $directory = $this->world->directory();
    $last = $directory->list(new DoctorFilters, 'en', $directory->list(new DoctorFilters, 'en', null, 2)->nextCursor, 2);
    DB::table('doctors')->whereIn('id', [$ids['Aleya'], $ids['Bimal']])->update(['is_bookable' => false]);
    $back = $directory->list(new DoctorFilters, 'en', $last->prevCursor, 2);
    expect([array_column(array_map(fn (DoctorCard $card): array => $card->toArray(), $back->items), 'name'), $back->prevCursor, $back->nextCursor])->toBe([['Chitra'], null, null]);
});

it('reads the page in one query and each relation in one more, whatever the number of doctors', function (): void {
    foreach (range(1, 5) as $i) {
        $this->world->publicDoctor("Doctor {$i}", DoctorDirectoryContract::at("+{$i} hours"));
    }
    ($this->list)();
    DB::enableQueryLog();
    ($this->list)();
    $sql = array_column(DB::getQueryLog(), 'query');
    expect(count(array_filter($sql, fn (string $query): bool => str_contains($query, 'doctor') || str_contains($query, 'slots'))))->toBe(3);
});

it('names its columns: nothing private of a doctor can come along', function (): void {
    $doctor = $this->world->doctor([
        'contact_phone' => '+8801700999888', 'bio_en' => 'Public words', 'pending_bio_en' => 'MARKER-PENDING-BIO', 'pending_submitted_at' => '2027-01-14 00:00:00+00',
        'payout_account_enc' => 'MARKER-PAYOUT', 'bmdc_number' => 'SAMPLE-77',
    ], DoctorDirectoryContract::at('+1 hour'));
    $directory = app(DoctorDirectoryAdapter::class);
    $sent = json_encode([$directory->find($doctor->id, 'en')->toArray(), ($this->list)()->items[0]->toArray(), $directory->options('en')]);

    expect($sent)->toContain('Public words')->toContain('SAMPLE-77')
        ->not->toContain('1700999888')->not->toContain('MARKER')->not->toContain($doctor->user_id)->not->toContain('approved')->not->toContain('"sex"');
});
