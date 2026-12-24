<?php

declare(strict_types=1);

use App\Modules\Doctors\Jobs\SendDocumentMissingNoticesJob;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Support\OperationsNotices;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;

/*
 * Two notices are told once (plan-WP-11 decisions 11 and 20). The look for an earlier one stands under a lock of the
 * transaction, so the notice has to be written before that lock goes: written after the commit, a second run could look in
 * between and tell it again. The open transaction of each test is the moment in which the second run still waits.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    ReviewFixtures::templates('doctor.document_missing', 'staff.doctor_application_not_erased');
});

it('writes "a document is needed" while the lock is still held', function (): void {
    $doctor = ReviewFixtures::doctor();
    $type = DoctorDocumentType::factory()->create(['code' => 'indemnity', 'is_required' => true, 'required_when' => 'always', 'is_active' => true]);

    DB::transaction(function () use ($doctor, $type): void {
        app()->call([new SendDocumentMissingNoticesJob($type->code), 'handle']);
        expect(ReviewFixtures::notices($doctor->user_id))->toBe(['doctor.document_missing']);
        app()->call([new SendDocumentMissingNoticesJob($type->code), 'handle']);
    });

    expect(ReviewFixtures::notices($doctor->user_id))->toBe(['doctor.document_missing']);
});

it('writes "could not be erased" to every admin and operator while the lock is still held', function (): void {
    $staff = [AccessFixtures::staff(['ADM'], 'Admin One'), AccessFixtures::staff(['OPS'], 'Operator One')];
    $doctor = ReviewFixtures::application('rejected');
    $told = fn (): array => array_map(fn ($user): int => AccessFixtures::notices($user, 'staff.doctor_application_not_erased'), $staff);

    DB::transaction(function () use ($doctor, $told): void {
        OperationsNotices::notErased($doctor->id);
        expect($told())->toBe([1, 1]);
        OperationsNotices::notErased($doctor->id);
    });

    expect($told())->toBe([1, 1]);
});
