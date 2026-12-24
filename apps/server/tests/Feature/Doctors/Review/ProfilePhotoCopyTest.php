<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Modules\Doctors\Actions\Application\SubmitProfileChange;
use App\Modules\Doctors\Actions\Review\DecideProfileChange;
use App\Modules\Doctors\Support\DoctorPhotoFiles;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\ReviewFixtures;

/*
 * A photo of a doctor is two files, the picture and its small copy (plan-WP-11 decision 18). Whatever a reviewer decides about
 * a new one (decision 47), both files of the picture that lost are gone and both of the other one stay. A copy left behind
 * would be a photo of a person that no page and no job finds again. Runs against the test buckets.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    ReviewFixtures::templates('doctor.profile_change_decided', 'staff.doctor_application_waiting');
    $this->reviewer = AccessFixtures::actor(['ML']);
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('removes the small copy together with the photo that lost', function (bool $isAccepted): void {
    $photos = app(DoctorPhotoFiles::class);
    $doctor = ReviewFixtures::doctor();
    $live = $photos->store($doctor->id, ApplyFixtures::picture(), $doctor->user_id);
    DB::table('doctors')->where('id', $doctor->id)->update(['photo_file_id' => $live->id]);
    app(SubmitProfileChange::class)->handle($doctor->user, [], ApplyFixtures::picture(seed: 7));
    $new = StoredFile::query()->findOrFail($doctor->refresh()->pending_photo_file_id);
    $filesOf = fn (StoredFile $photo): array => [$photo, $photos->smallOf($photo) ?? throw new RuntimeException('no small copy')];
    [$lost, $kept] = $isAccepted ? [$filesOf($live), $filesOf($new)] : [$filesOf($new), $filesOf($live)];

    app(DecideProfileChange::class)->handle($this->reviewer, $doctor->id, $isAccepted, 'seen', ReviewFixtures::version('doctors', $doctor->id));

    expect($doctor->refresh()->photo_file_id)->toBe($kept[0]->id)
        ->and(array_map(ApplyFixtures::objectExists(...), $lost))->toBe([false, false])
        ->and(array_map(ApplyFixtures::objectExists(...), $kept))->toBe([true, true]);
})->with(['accepted: the old one goes' => true, 'declined: the new one goes' => false]);
