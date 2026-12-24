<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Policies\CredentialFilePolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;

/*
 * The documents tab of a working doctor (review of W11-B: H2, L7, L9, L10, L11): the button that corrects dates, what stands after
 * the last day, what the reader has not opened yet, and a list that does not grow without a limit. Runs against the test buckets.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    $this->reviewer = AccessFixtures::actor(['ML']);
});

afterEach(fn () => ReviewPages::sweep());

/** @return array<string, mixed> the content of the tab */
function wp11b_tab(Doctor $doctor, string $more = ''): array
{
    return ReviewPages::open(test(), "/admin/doctors/{$doctor->id}?tab=credentials{$more}", 'admin/doctors/show')['credentials'];
}

/** @return list<bool|null> what each page of this document says about the reader */
function wp11b_isOpened(Doctor $doctor, DoctorCredential $paper): array
{
    return array_column(collect(wp11b_tab($doctor)['credentials'])->firstWhere('id', $paper->id)['files'], 'isOpened');
}

function wp11b_queries(Closure $work): int
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    $work();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

describe('the correction of the dates', function (): void {
    it('is offered on accepted documents, saves, and shows what it left standing', function (): void {
        $doctor = ReviewFixtures::doctor('2032-12-31');
        $waiting = ReviewFixtures::paper($doctor, 'nid');
        $shift = CalendarFixtures::shift([$doctor->id], '2027-01-20 11:00', '2027-01-20 17:00');
        $tab = wp11b_tab($doctor);
        $rows = collect($tab['credentials']);
        $row = $rows->firstWhere('typeCode', 'bmdc_registration');

        expect($rows->whereNotNull('correctDates')->pluck('status')->unique()->values()->all())->toBe(['verified'])
            ->and($rows->firstWhere('id', $waiting->id)['correctDates'])->toBeNull()
            ->and($row['correctDates'])->toBe(['url' => url("/admin/doctors/{$doctor->id}/credentials/{$row['id']}/dates"), 'stepUp' => true])
            ->and($tab['afterEnd'])->toBeNull();

        ReviewPages::send($this, 'PATCH', $row['correctDates']['url'], ['version' => $row['version'], 'expires_on' => '2027-01-18', 'issued_on' => null, 'reason' => 'the year was typed wrong'])
            ->assertStatus(303)->assertRedirect("/admin/doctors/{$doctor->id}?tab=credentials")->assertSessionHasNoErrors();

        $after = wp11b_tab($doctor)['afterEnd'];
        expect($after['until'])->toBe('2027-01-18')
            ->and($after['slots'])->toBe([])
            ->and($after['slotCount'])->toBe(0)
            // The Monday of that week; a medical lead manages the roster.
            ->and($after['shifts'])->toBe([['id' => $shift, 'startsAt' => '2027-01-20T05:00:00Z', 'endsAt' => '2027-01-20T11:00:00Z', 'rosterUrl' => url('/admin/roster?week=2027-01-18')]]);
    });

    it('goes back with a word on the field, and keeps nothing that was typed', function (): void {
        $doctor = ReviewFixtures::doctor();
        $row = collect(wp11b_tab($doctor)['credentials'])->firstWhere('typeCode', 'bmdc_registration');

        ReviewPages::send($this, 'PATCH', $row['correctDates']['url'], ['version' => $row['version'], 'expires_on' => '31 Dec', 'reason' => 'MARKER-REASON'])->assertStatus(303)->assertSessionHasErrors('expires_on');
        ReviewPages::send($this, 'PATCH', $row['correctDates']['url'], ['version' => $row['version'], 'expires_on' => '2072-12-31', 'reason' => 'MARKER-REASON'])->assertStatus(303)->assertSessionHasErrors();

        expect(session('errors')->all()[0])->not->toMatch('/^[a-z_.]+$/')
            ->and(json_encode(session()->all(), JSON_THROW_ON_ERROR))->not->toContain('MARKER-REASON');
    });

    it('is not offered to who the doctor is, on a doctor who left, or without the key', function (): void {
        $left = ReviewFixtures::doctor(values: ['status' => 'left']);
        expect(array_filter(array_column(wp11b_tab($left)['credentials'], 'correctDates')))->toBe([])
            ->and(wp11b_tab($left)['afterEnd'])->toBeNull();

        $own = ReviewFixtures::doctor('2027-01-18');
        CalendarFixtures::shift([$own->id], '2027-01-20 11:00', '2027-01-20 17:00');
        ReviewPages::samePerson($this->reviewer, $own);
        $tab = wp11b_tab($own);
        expect(array_filter(array_column($tab['credentials'], 'correctDates')))->toBe([])
            ->and($tab['afterEnd'])->toBeNull();
    });
});

describe('what the reader has not opened', function (): void {
    it('is said for each page, and only this reader\'s own openings count', function (): void {
        $doctor = ReviewFixtures::doctor();
        $paper = ReviewFixtures::paper($doctor, 'degree_certificate');
        ReviewPages::file($paper);
        ReviewPages::file($paper, sort: 2);
        expect(wp11b_isOpened($doctor, $paper))->toBe([false, false]);

        $files = collect(wp11b_tab($doctor)['credentials'])->firstWhere('id', $paper->id)['files'];
        $this->get($files[1]['link'])->assertOk();
        expect(wp11b_isOpened($doctor, $paper))->toBe([false, true]);

        // A colleague has opened nothing.
        AccessFixtures::actor(['ML']);
        expect(wp11b_isOpened($doctor, $paper))->toBe([false, false]);
    });

    it('is a word and no wall: a document that was never opened can be accepted', function (): void {
        $doctor = ReviewFixtures::doctor();
        $paper = ReviewFixtures::paper($doctor, 'degree_certificate');
        $row = collect(wp11b_tab($doctor)['credentials'])->firstWhere('id', $paper->id);

        ReviewPages::send($this, 'POST', $row['decide']['url'], ['version' => $row['version'], 'decision' => 'verified'])->assertSessionHasNoErrors();
        expect($paper->refresh()->status)->toBe('verified');
    });

    it('is on the page of an application too, and never on the own record', function (): void {
        $doctor = ReviewFixtures::application();
        $files = fn (): array => array_unique(array_column(array_merge(...array_column(
            ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show')['credentials'], 'files')), 'isOpened'));
        ReviewPages::file(DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'nid')->sole());
        expect($files())->toBe([false]);

        ReviewPages::samePerson($this->reviewer, $doctor);
        expect($files())->toBe([null]);
    });
});

describe('a long history', function (): void {
    it('is folded: what waits, what stands, and the newest of a kind that has neither', function (): void {
        $doctor = ReviewFixtures::doctor();
        $waiting = ReviewFixtures::paper($doctor, 'bmdc_registration');
        ReviewFixtures::paper($doctor, 'bmdc_registration', 'superseded');
        ReviewFixtures::paper($doctor, 'other', 'rejected', ['created_at' => '2027-01-01 06:00:00+00']);
        $newest = ReviewFixtures::paper($doctor, 'other', 'rejected', ['created_at' => '2027-01-02 06:00:00+00']);

        $tab = wp11b_tab($doctor);
        expect(array_column($tab['credentials'], 'id'))->toHaveCount(6)->toContain($waiting->id, $newest->id)
            ->and(collect($tab['credentials'])->countBy('status')->all())->toEqual(['verified' => 4, 'pending' => 1, 'rejected' => 1])
            ->and($tab['older'])->toBe(['count' => 2, 'url' => url("/admin/doctors/{$doctor->id}?tab=credentials&older=1")]);

        $all = wp11b_tab($doctor, '&older=1');
        expect($all['credentials'])->toHaveCount(8)->and($all['older'])->toBeNull();
        expect(wp11b_tab(ReviewFixtures::doctor())['older'])->toBeNull();
    });

    it('costs the same number of questions with 40 old documents as with one', function (): void {
        $few = ReviewFixtures::doctor();
        ReviewFixtures::paper($few, 'bmdc_registration', 'superseded');
        $many = ReviewFixtures::doctor();
        foreach (range(1, 40) as $n) {
            ReviewFixtures::paper($many, 'bmdc_registration', 'superseded');
        }
        wp11b_tab($few); // The settings and the rights are read and kept now.

        $one = wp11b_queries(fn () => wp11b_tab($few));
        $forty = wp11b_queries(fn () => wp11b_tab($many));

        expect($forty)->toBe($one)->and(wp11b_tab($many)['older']['count'])->toBe(40);
    });
});

it('has no address to save on the own record or on a doctor who left', function (Closure $given, bool $isOffered): void {
    $doctor = $given($this->reviewer);
    $actions = ReviewPages::open($this, "/admin/doctors/{$doctor->id}?tab=profile", 'admin/doctors/show')['profile']['actions'];

    expect(array_map(is_null(...), $actions))->toBe(array_fill_keys(['saveIdentity', 'saveSpecialities', 'correctBmdc'], ! $isOffered));
})->with([
    'at work' => [fn (User $reader): Doctor => ReviewFixtures::doctor(), true],
    'suspended' => [fn (User $reader): Doctor => ReviewFixtures::doctor(values: ['status' => 'suspended']), true],
    'left' => [fn (User $reader): Doctor => ReviewFixtures::doctor(values: ['status' => 'left']), false],
    'the own record' => [function (User $reader): Doctor {
        ReviewPages::samePerson($reader, $doctor = ReviewFixtures::doctor());

        return $doctor;
    }, false],
]);

it('opens no file of an erased application, should one outlive it', function (): void {
    $doctor = ReviewFixtures::application('rejected');
    $file = ReviewPages::file(DoctorCredential::query()->where('doctor_id', $doctor->id)->where('type', 'nid')->sole());
    expect(Gate::forUser($this->reviewer)->allows(CredentialFilePolicy::VIEW, $file))->toBeTrue();

    DB::table('doctors')->where('id', $doctor->id)->update(['erased_at' => '2027-01-14 06:00:00+00']);

    expect(Gate::forUser($this->reviewer)->allows(CredentialFilePolicy::VIEW, $file))->toBeFalse();
    $this->postJson("/admin/doctors/credential-files/{$file->id}/link", ['reason' => 'x'])->assertNotFound();
});
