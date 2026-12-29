<?php

declare(strict_types=1);

use App\Core\Directory\DoctorIdentityCheck;
use App\Core\Directory\EverybodyIsTheDoctor;
use App\Core\Directory\NoVideoDoctors;
use App\Core\Directory\VideoDoctors;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Support\Facades\DB;

/*
 * The two questions of the health videos to the Doctors module (plan-WP-23 decisions 15 and 19), and what stands in the Core
 * while nobody answers them: no doctor's video is shown, and nobody may decide about one.
 */

it('shows no doctor, and names none, until a module answers', function (): void {
    $doctor = Doctor::factory()->create();
    [$condition, $values] = (new NoVideoDoctors)->visible();

    expect(DB::table('doctors as d')->whereRaw($condition, $values)->count())->toBe(0)
        ->and((new NoVideoDoctors)->named([$doctor->id], 'en'))->toBe([]);
});

it('takes everybody for the doctor of the video until a module answers, so nobody approves', function (): void {
    expect((new EverybodyIsTheDoctor)->isSelf(User::factory()->create(), Doctor::factory()->create()->id))->toBeTrue();
});

it('has an answer to both questions in the container', function (): void {
    expect(app(VideoDoctors::class))->toBeInstanceOf(VideoDoctors::class)
        ->and(app(DoctorIdentityCheck::class))->toBeInstanceOf(DoctorIdentityCheck::class);
});
