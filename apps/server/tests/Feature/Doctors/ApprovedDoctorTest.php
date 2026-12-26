<?php

declare(strict_types=1);

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\DoctorRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FlowsFixtures;

uses(RefreshDatabase::class);

/*
 * Whose login reads the papers of a patient as a doctor (plan-WP-12 decision 6, plan-WP-18 decision 42): an approved doctor and
 * nobody else. The end of a registration is another question (BookableCheck::mayPractise) and closes nothing here.
 */

beforeEach(function (): void {
    FlowsFixtures::boot();
});

it('is the approved doctor alone', function (array $values, bool $is): void {
    $doctor = Doctor::factory()->create(['is_bookable' => false, ...$values]);

    expect(ApprovedDoctor::idOf($doctor->user))->toBe($is ? $doctor->id : null)
        ->and(ApprovedDoctor::ids($doctor->user)->pluck('id')->all())->toBe($is ? [$doctor->id] : [])
        ->and(DoctorRows::supervisingIds($doctor->user)->pluck('id')->all())->toBe($is ? [$doctor->id] : []);
})->with([
    'approved' => [['status' => 'approved'], true],
    'approved, the registration has ended' => [['status' => 'approved', 'credentials_valid_until' => '2027-01-14'], true],
    'approved and hidden from the list' => [['status' => 'approved', 'is_hidden' => true], true],
    'suspended' => [['status' => 'suspended'], false],
    'left' => [['status' => 'left'], false],
    'left and erased' => [['status' => 'left', 'erased_at' => '2027-01-14 00:00:00+00'], false],
    'an applicant' => [['status' => 'applied'], false],
    'rejected' => [['status' => 'rejected'], false],
]);

it('is nobody for a guest and for a login without a doctor', function (): void {
    $patient = FlowsFixtures::login(['PAT']);

    expect(ApprovedDoctor::idOf(null))->toBeNull()->and(ApprovedDoctor::idOf($patient))->toBeNull();
});
