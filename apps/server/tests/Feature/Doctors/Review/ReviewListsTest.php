<?php

declare(strict_types=1);

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Models\DoctorSpeciality;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\OwnRecords;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;

/*
 * What waits for a reviewer (AD-10, four lists) and the list of doctors (AD-12): who is in it, in which order, what a filter
 * leaves, and that a longer list asks no more questions (plan-WP-11 decisions 16, 17, 20, 47 and R9).
 */

const WP11B_QUEUE = '/admin/doctor-applications';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->reviewer = AccessFixtures::actor(['ML']);
    AccessFixtures::profile($this->reviewer, 'Reviewer One', 'A-90001');
});

/** @return array<string, mixed> */
function wp11b_queue(string $query = ''): array
{
    return ReviewPages::open(test(), WP11B_QUEUE.$query, 'admin/doctor-applications/index');
}

/** @return list<string> */
function wp11b_names(array $list, string $key = 'name'): array
{
    return array_column($list['data'], $key);
}

/** @return array<string, int> */
function wp11b_counts(array $page): array
{
    return array_column($page['tabs'], 'count', 'key');
}

describe('the applications', function (): void {
    it('are the ones that wait, oldest first, and a draft moves nothing', function (): void {
        ReviewFixtures::application('under_review', ['full_name' => 'Second', 'submitted_at' => '2027-01-12 06:00:00+00']);
        ReviewFixtures::application('applied', ['full_name' => 'First', 'submitted_at' => '2027-01-10 06:00:00+00', 'bmdc_number' => 'SAMPLE-700']);
        ReviewFixtures::application('rejected', ['full_name' => 'Gone', 'submitted_at' => '2027-01-09 06:00:00+00']);
        $before = wp11b_queue();
        expect(wp11b_names($before['applications']))->toBe(['First', 'Second'])
            ->and($before['tab'])->toBe('applications')
            ->and([$before['renewals'], $before['profileChanges'], $before['documentsMissing']])->toBe([null, null, null])
            ->and(wp11b_counts($before))->toBe(['applications' => 2, 'renewals' => 0, 'profile_changes' => 0, 'documents_missing' => 0]);

        // Somebody began an application with the number of "First" and never sent it.
        ReviewFixtures::application('draft', ['full_name' => 'Draft', 'bmdc_number' => 'SAMPLE-7-00']);
        expect(wp11b_queue()['applications'])->toBe($before['applications'])
            ->and(wp11b_counts(wp11b_queue()))->toBe(wp11b_counts($before));
    });

    it('are filtered by status, speciality, day and a number that somebody else has too', function (): void {
        $eye = Speciality::factory()->create();
        $one = ReviewFixtures::application('applied', ['full_name' => 'One', 'submitted_at' => '2027-01-10 17:59:59+00', 'bmdc_number' => 'SAMPLE-800']);
        // After midnight in Dhaka: the next day.
        ReviewFixtures::application('applied', ['full_name' => 'Two', 'submitted_at' => '2027-01-10 18:00:00+00']);
        ReviewFixtures::application('rejected', ['full_name' => 'Three', 'submitted_at' => '2027-01-08 06:00:00+00', 'bmdc_number' => 'SAMPLE-8-00']);
        DoctorSpeciality::factory()->create(['doctor_id' => $one->id, 'speciality_id' => $eye->id, 'is_primary' => false]);

        expect(wp11b_names(wp11b_queue('?filter[status]=rejected')['applications']))->toBe(['Three'])
            ->and(wp11b_names(wp11b_queue("?filter[speciality]={$eye->id}")['applications']))->toBe(['One'])
            ->and(wp11b_names(wp11b_queue('?filter[waitingSince]=2027-01-10')['applications']))->toBe(['One'])
            ->and(wp11b_names(wp11b_queue('?filter[numberClash]=1')['applications']))->toBe(['One'])
            ->and(wp11b_names(wp11b_queue('?filter[numberClash]=0')['applications']))->toBe(['Two'])
            ->and(wp11b_queue('?filter[numberClash]=1')['filters'])->toBe(['status' => null, 'speciality' => null, 'waitingSince' => null, 'numberClash' => true]);
    });

    it('answer a filter that is none, and never say that drafts exist', function (string $query, string $said): void {
        $answer = $this->getJson(WP11B_QUEUE.'?'.$query)->assertUnprocessable();
        expect($answer->getContent())->toContain($said)->not->toContain('draft');
    })->with([
        'a word' => ['filter[status]=nothing', 'This is not a status of an application.'],
        'a draft' => ['filter[status]=draft', 'This is not a status of an application.'],
        'no id' => ['filter[speciality]=1', 'This is not an id.'],
        'no day' => ['filter[waitingSince]=2027-02-30', 'Send a day as YYYY-MM-DD.'],
        'no yes or no' => ['filter[numberClash]=maybe', 'Send 1 or 0.'],
    ]);

    it('are there under a tab that is one of the four', function (): void {
        ReviewPages::visit($this, WP11B_QUEUE.'?tab=drafts')->assertNotFound();
        ReviewPages::visit($this, WP11B_QUEUE.'?tab[]=renewals')->assertNotFound();
    });
});

describe('the documents to renew', function (): void {
    it('say how many days are left before free times are lost: the end less the days of the slot rule', function (): void {
        $ahead = 30;
        ReviewFixtures::setting('slots.generate_ahead_days', $ahead);
        // Today is 15 January 2027 in Dhaka.
        $soon = ReviewFixtures::doctor('2027-02-24', ['full_name' => 'Soon']);
        $begun = ReviewFixtures::doctor('2027-01-20', ['full_name' => 'Begun']);
        $first = ReviewFixtures::paper($soon, 'bmdc_registration', 'pending', ['created_at' => '2027-01-13 06:00:00+00']);
        ReviewFixtures::paper($begun, 'bmdc_registration', 'pending', ['created_at' => '2027-01-14 06:00:00+00']);
        ReviewFixtures::paper($soon, 'background', 'pending', ['created_at' => '2027-01-14 08:00:00+00']);
        // A document of an application is no renewal.
        ReviewFixtures::application();

        $page = wp11b_queue('?tab=renewals');
        expect(array_map(fn (array $row): array => [$row['doctorName'], $row['typeName']['en'] !== '', $row['currentExpiresOn'], $row['daysUntilTimesLost']], $page['renewals']['data']))->toBe([
            ['Soon', true, '2027-02-24', 10],
            ['Begun', true, '2027-01-20', -25],
            ['Soon', true, null, null],
        ])
            ->and($page['renewals']['data'][0]['showUrl'])->toBe(url("/admin/doctors/{$soon->id}?tab=credentials"))
            ->and(wp11b_counts($page)['renewals'])->toBe(3);

        DB::table('doctor_credentials')->where('id', $first->id)->update(['status' => 'rejected', 'verified_by' => $this->reviewer->id, 'verified_at' => '2027-01-15 06:00:00+00', 'check_note' => 'x']);
        expect(wp11b_counts(wp11b_queue())['renewals'])->toBe(2);
    });
});

it('lists the public words that wait, and says which kind', function (): void {
    ReviewFixtures::doctor(values: ['full_name' => 'Bio', 'bio_en' => 'old', 'pending_bio_en' => 'new', 'pending_submitted_at' => '2027-01-14 06:00:00+00']);
    ReviewFixtures::doctor(values: ['full_name' => 'None']);

    $page = wp11b_queue('?tab=profile_changes');
    expect(array_map(fn (array $row): array => [$row['doctorName'], $row['changes']], $page['profileChanges']['data']))->toBe([['Bio', ['bio']]])
        ->and(wp11b_counts($page)['profile_changes'])->toBe(1);
});

it('lists the doctors who lack a document that is asked for now', function (): void {
    $doctor = ReviewFixtures::doctor(values: ['full_name' => 'Lacks']);
    DB::table('doctor_credentials')->where('doctor_id', $doctor->id)->where('type', 'background')->update(['status' => 'expired']);
    ReviewFixtures::doctor(values: ['full_name' => 'Whole']);

    $page = wp11b_queue('?tab=documents_missing');
    expect(wp11b_names($page['documentsMissing'], 'doctorName'))->toBe(['Lacks'])
        ->and($page['documentsMissing']['data'][0]['missing'])->toBe([DoctorDocumentType::query()->where('code', 'background')->get()->map(fn ($type): array => ['bn' => $type->name_bn, 'en' => $type->name_en])->sole()]);
});

describe('the doctors', function (): void {
    it('are the ones who work or worked here, by name, with the tasks for a reviewer alone', function (): void {
        $b = ReviewFixtures::doctor('2027-01-20', ['full_name' => 'B']);
        ReviewFixtures::doctor(values: ['full_name' => 'A', 'status' => 'suspended']);
        ReviewFixtures::doctor(values: ['full_name' => 'C', 'is_hidden' => true]);
        ReviewFixtures::application(values: ['full_name' => 'Applicant']);
        ReviewFixtures::paper($b, 'bmdc_registration', 'pending', ['expires_on' => '2032-12-31']);
        $open = fn (string $query = ''): array => ReviewPages::open($this, "/admin/doctors{$query}", 'admin/doctors/index');

        $page = $open();
        expect(wp11b_names($page['doctors']))->toBe(['A', 'B', 'C'])
            ->and($page['doctors']['data'][1])->toMatchArray(['hasRenewalWaiting' => true, 'isDocumentMissing' => false, 'isBookable' => true, 'credentialsValidUntil' => '2027-01-20'])
            ->and(wp11b_names($open('?filter[status]=suspended')['doctors']))->toBe(['A'])
            ->and(wp11b_names($open('?filter[bookable]=1')['doctors']))->toBe(['B'])
            ->and(wp11b_names($open('?filter[expiring]=1')['doctors']))->toContain('B')->not->toContain('C')
            ->and($open('?filter[expiring]=1')['filters'])->toBe(['status' => null, 'speciality' => null, 'bookable' => null, 'expiring' => true]);
        $this->getJson('/admin/doctors?filter[status]=applied')->assertUnprocessable();

        // Whoever plans times opens the list too, and is not told what waits at the reviewers (R9, L2).
        $role = AccessFixtures::customRole('OPS', 'PLAN');
        DB::statement("DELETE FROM role_permissions USING permissions p WHERE p.id = permission_id AND role_id = ? AND p.key LIKE 'doctors.%' AND p.key <> 'doctors.schedules.edit_any'", [$role->id]);
        AccessFixtures::actor(['PLAN']);
        expect($open()['doctors']['data'][1])->toMatchArray(['hasRenewalWaiting' => null, 'isDocumentMissing' => null]);
    });
});

it('asks the same number of questions for one row and for many', function (string $url, Closure $more): void {
    $more(1);
    ReviewPages::visit($this, $url)->assertOk();
    $count = function () use ($url): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ReviewPages::visit($this, $url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $one = $count();
    $more(5);

    expect($count())->toBe($one);
})->with([
    'applications' => [WP11B_QUEUE, fn () => function (int $n): void {
        foreach (range(1, $n) as $i) {
            ReviewFixtures::application();
        }
    }],
    'renewals' => [WP11B_QUEUE.'?tab=renewals', fn () => function (int $n): void {
        foreach (range(1, $n) as $i) {
            ReviewFixtures::paper(ReviewFixtures::doctor(), 'bmdc_registration');
        }
    }],
    'documents missing' => [WP11B_QUEUE.'?tab=documents_missing', fn () => function (int $n): void {
        foreach (range(1, $n) as $i) {
            DB::table('doctor_credentials')->where('doctor_id', ReviewFixtures::doctor()->id)->where('type', 'background')->update(['status' => 'expired']);
        }
    }],
    'doctors' => ['/admin/doctors', fn () => function (int $n): void {
        foreach (range(1, $n) as $i) {
            ReviewFixtures::doctor();
        }
    }],
]);

it('holds the rule of the own record for a list and for one row together', function (string $same): void {
    AccessFixtures::sampleModeOff();
    $own = ReviewFixtures::application(values: ['bmdc_number' => $same === 'number' ? 'A 90-001' : 'A-10001']);
    $others = [ReviewFixtures::application(values: ['bmdc_number' => 'A-10002']), ReviewFixtures::doctor()];
    if ($same === 'phone') {
        ReviewPages::samePerson($this->reviewer, $own);
    }
    $ids = Doctor::query()->pluck('id')->all();

    $one = array_values(array_filter($ids, fn (string $id): bool => app(NotSelfRule::class)->isSelf($this->reviewer, $id)));
    $rule = app(OwnRecords::class);
    expect($one)->toBe([$own->id])
        ->and($rule->among($this->reviewer, $ids))->toBe($one)
        ->and($rule->among($this->reviewer, []))->toBe([])
        ->and($rule->among($this->reviewer, [$others[0]->id]))->toBe([]);
    // Without a phone and a number nothing is compared with nothing.
    $blank = AccessFixtures::staff(['ML']);
    expect($rule->among($blank, $ids))->toBe([]);
})->with(['phone', 'number']);

it('keeps a document that waits out of the hands of a list', function (): void {
    ReviewFixtures::application(values: ['full_name' => 'One']);
    $json = json_encode(wp11b_queue(), JSON_THROW_ON_ERROR);
    expect($json)->not->toContain('credential-files')
        ->and(DoctorCredential::query()->count())->toBe(4);
});
