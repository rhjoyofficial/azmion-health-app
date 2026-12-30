<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataMap;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\UserDataSection;
use App\Core\Ids\SystemActor;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Models\ScheduleTemplate;
use App\Modules\Payments\Contracts\PayoutAccount;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationErasureFixtures as Erasing;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;

/*
 * The data of a doctor login for an export and an erasure (plan-WP-11 decision 19): one section, `doctors.profile`, for a
 * login that has no person. Nothing calls it yet but tests; the retention sweep of WP-25 will.
 */

beforeEach(function (): void {
    ApplyFixtures::boot();
    ApplyFixtures::templates(Erasing::FILES_LEFT, Erasing::KEPT);
    $this->section = collect(app(PersonDataRegistry::class)->userSections())->sole(fn (UserDataSection $one): bool => $one->key() === 'doctors.profile');
});

afterEach(function (): void {
    ApplyFixtures::forgetObjects();
});

it('is the one that handles the rows of this work package in the map', function (): void {
    $map = app(PersonDataMap::class);
    $own = array_filter($map->rows(), fn (array $row): bool => $row['owner_wp'] === 'WP-11');

    expect(array_keys($own))->toBe(['doctors.user_id', 'doctor_consent_records.given_by_user_id', 'duty_shift_swap_requests.note', 'duty_shift_swap_requests.decided_reason']);
    foreach ($own as $column => $row) {
        expect([$row['subject'], $row['export'], $row['implemented']])->toBe(['user', 'doctors.profile', true], $column);
    }
    expect($map->claimProblems(app(PersonDataRegistry::class)))->toBe([]);
});

it('gives a doctor everything of the own record, and nobody else in it', function (): void {
    ['doctor' => $doctor, 'files' => $files] = Erasing::everywhere('approved');
    ScheduleTemplate::factory()->create(['doctor_id' => $doctor->id]);
    $reviewer = FactorsFixtures::user(['ML']);
    DB::table('doctor_approval_reviews')->insert(['doctor_id' => $doctor->id, 'reviewer_id' => $reviewer->id, 'checklist' => '[]', 'decision' => 'request_changes',
        'reason' => 'Send a sharper scan', 'decided_at' => '2027-01-02 06:00:00+00', 'created_at' => '2027-01-02 06:00:00+00']);
    $seat = DutyShiftMember::factory()->create(['doctor_id' => $doctor->id]);
    DutyShiftSwapRequest::factory()->create(['duty_shift_member_id' => $seat->id, 'status' => 'declined', 'note' => 'A family matter',
        'decided_by' => $reviewer->id, 'decided_at' => Erasing::NOW, 'decided_reason' => 'Nobody is free']);

    $data = $this->section->exportForUser($doctor->user_id);

    expect(array_keys($data))->toBe(['profile', 'degrees', 'specialities', 'documents', 'decisions', 'consents', 'weekly_plan', 'days_off', 'shifts', 'fee_offers', 'swap_requests'])
        ->and($data['profile'])->toMatchArray(['name' => Erasing::NAME, 'title' => 'Prof.', 'bmdc_number' => $doctor->bmdc_number, 'contact_phone' => '+8801700000123', 'payout_account' => '0123456789', 'bio_en' => 'I treat children.'])
        ->and($data['documents'][0]['type'])->toBe('nid')
        ->and(array_column($data['documents'][0]['files'], 'id'))->toBe([$files[0]->id, $files[1]->id])
        ->and($data['decisions'])->toBe([['decision' => 'request_changes', 'reason' => 'Send a sharper scan', 'at' => '2027-01-02T06:00:00Z']])
        ->and($data['swap_requests'][0])->toMatchArray(['status' => 'declined', 'note' => 'A family matter', 'answer' => 'Nobody is free']);
    foreach (['degrees', 'specialities', 'consents', 'weekly_plan', 'shifts', 'fee_offers'] as $part) {
        expect($data[$part])->toHaveCount(1, $part);
    }
    expect(json_encode($data, JSON_THROW_ON_ERROR))->not->toContain($reviewer->id)
        ->not->toContain((string) DB::table('staff_profiles')->where('user_id', $reviewer->id)->value('display_name') ?: 'nobody');
});

it('writes the account of payouts so that a person can read it', function (): void {
    $doctor = Erasing::application('approved');
    $doctor->forceFill(['payout_account_enc' => (new PayoutAccount('bank', 'Shirin Akter', 'City Bank', 'Dhanmondi', '1234567890123'))->toText()])->save();

    expect($this->section->exportForUser($doctor->user_id)['profile']['payout_account'])
        ->toBe(['method' => 'bank', 'holder' => 'Shirin Akter', 'provider' => 'City Bank', 'branch' => 'Dhanmondi', 'number' => '1234567890123']);
});

it('keeps a first yes of two to itself until the decision stands', function (): void {
    $doctor = Erasing::application('under_review', ['submitted_at' => '2027-01-10 06:00:00+00']);
    ApplyFixtures::reviewed($doctor, 'request_changes', '2027-01-05 06:00:00+00', 'An earlier round');
    ApplyFixtures::reviewed($doctor, 'approve', '2027-01-12 06:00:00+00', 'Looks right to me');

    expect(array_column($this->section->exportForUser($doctor->user_id)['decisions'], 'reason'))->toBe(['An earlier round']);
});

it('has nothing for a login without a doctor record', function (): void {
    expect($this->section->exportForUser(FactorsFixtures::user([], kind: 'doctor')->id))->toBe([]);
});

it('erases by what the doctor is: an application whole, of a doctor who left the working data', function (): void {
    $application = Erasing::application('rejected');
    $left = Erasing::application('left');
    $run = Erasing::run('retention', 'a.rule', 'a value');

    $this->section->eraseForUser($application->user_id, $run);
    $this->section->eraseForUser($left->user_id, $run);

    expect(Erasing::isErased($application))->toBeTrue()
        ->and(Erasing::isErased($left))->toBeFalse()
        ->and($left->refresh()->bio_en)->toBeNull()
        ->and(DB::table('deletion_logs')->where('data_type', 'doctors')->where('job_run_id', $run->jobRunId)->count())->toBe(2);
});

it('refuses for a doctor who works here, and says so when it has to wait', function (): void {
    $working = Erasing::application('approved');
    expect(fn () => $this->section->eraseForUser($working->user_id, Erasing::run()))->toThrow(LogicException::class);

    $held = Erasing::application('left');
    $patient = Erasing::patientWithTheNumberOf($held->user);
    LegalHold::factory()->create(['person_id' => DB::table('persons')->where('user_id', $patient->id)->value('id'), 'placed_by' => SystemActor::ID]);
    expect(fn () => $this->section->eraseForUser($held->user_id, Erasing::run()))->toThrow(RuntimeException::class, 'cannot be erased yet');
});
