<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\Models\StoredFile;
use App\Modules\Doctors\Actions\Application\SetDoctorPhoto;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\DoctorPhotoFiles;
use App\Modules\Doctors\Support\DoctorProblem;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplyFixtures;
use Tests\Support\HostilePdf;

/*
 * The photo of an application (plan-WP-11 decision 18): drawn again by the server, in its own folder, with a small copy
 * that goes with it. Runs against the test buckets, every object is removed afterwards.
 */

beforeEach(function (): void {
    ApplyFixtures::boot();
    $this->doctor = ApplyFixtures::applicant();
    ApplyFixtures::signIn($this->doctor);
    $this->send = fn (string $bytes, string $name = 'me.jpg') => ApplyFixtures::send('POST', '/console/application/photo', ['photo' => ApplyFixtures::upload($bytes, $name)]);
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('keeps a picture drawn again and a small copy, and nothing the camera wrote', function (): void {
    $sent = ApplyFixtures::pictureWithExif('GPS-HOME-ADDRESS');
    ($this->send)($sent)->assertStatus(303);

    $photo = StoredFile::query()->findOrFail($this->doctor->refresh()->photo_file_id);
    $small = app(DoctorPhotoFiles::class)->smallOf($photo);
    expect($photo->bucket)->toBe(Bucket::PublicMedia)
        ->and($photo->object_key)->toContain($this->doctor->id)
        ->and($photo->uploaded_by)->toBe($this->doctor->user_id)
        ->and(ApplyFixtures::objectBytes($photo))->not->toContain('GPS-HOME-ADDRESS')
        ->and($small?->mime)->toBe('image/webp')
        ->and(getimagesizefromstring(ApplyFixtures::objectBytes($small))[0])->toBe(256);
});

it('shows it to its owner on the page', function (): void {
    ($this->send)(ApplyFixtures::picture());
    $url = ApplyFixtures::props('/console/application', 'console/application/form')['photoUrl'];

    expect($url)->toBeString();
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
});

it('takes the old photo and its copy away when a new one comes', function (): void {
    ($this->send)(ApplyFixtures::picture(seed: 1));
    $old = StoredFile::query()->get();
    ($this->send)(ApplyFixtures::picture(seed: 2));

    expect($old)->toHaveCount(2)
        ->and(StoredFile::query()->whereNull('deleted_at')->count())->toBe(2)
        ->and($old->filter(fn (StoredFile $file): bool => ApplyFixtures::objectExists($file))->all())->toBe([])
        ->and($this->doctor->refresh()->photo_file_id)->not->toBeIn($old->modelKeys());
});

it('scales a large photo down and refuses what is no photo', function (): void {
    ($this->send)(ApplyFixtures::picture(2400, 1200));
    $photo = StoredFile::query()->findOrFail($this->doctor->refresh()->photo_file_id);
    expect(getimagesizefromstring(ApplyFixtures::objectBytes($photo)))->toMatchArray([0 => 1024, 1 => 512]);

    foreach (['picture_too_small' => ApplyFixtures::picture(200, 200), 'file_type' => HostilePdf::onePage()->end(), 'file_heic' => ApplyFixtures::heic(),
        'picture_unreadable' => "\xFF\xD8\xFF\xE0 not a picture"] as $code => $bytes) {
        ($this->send)($bytes)->assertStatus(303);
        expect(ApplyFixtures::errors())->toBe(['photo' => ApplyFixtures::words($code)]);
    }
    expect($this->doctor->refresh()->photo_file_id)->toBe($photo->id);
});

it('keeps no file when the application was sent meanwhile', function (): void {
    Doctor::query()->whereKey($this->doctor->id)->update(['status' => 'applied', 'submitted_at' => now()]);

    expect(fn () => app(SetDoctorPhoto::class)->handle($this->doctor->user, ApplyFixtures::picture()))->toThrow(DoctorProblem::class, 'application_closed')
        ->and(StoredFile::query()->whereNull('deleted_at')->count())->toBe(0)
        ->and(DB::table('doctors')->where('id', $this->doctor->id)->value('photo_file_id'))->toBeNull();
});
