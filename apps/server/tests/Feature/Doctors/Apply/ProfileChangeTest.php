<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Modules\Doctors\Models\Doctor;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;

/*
 * The own profile after the approval (plan-WP-11 decision 47): languages and the number to call are live at once; a new bio
 * or photo waits for a reviewer and the public page keeps the old one. Runs against the test buckets.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
    $this->doctor = ApplyFixtures::doctor(values: ['bio_bn' => 'পুরোনো লেখা', 'bio_en' => 'The old text.', 'contact_phone' => '+8801711111111']);
    ApplyFixtures::signIn($this->doctor);
    $this->change = fn (array $data) => ApplyFixtures::send('POST', '/console/profile/change', $data, from: '/console/profile');
    $this->own = fn (array $data) => ApplyFixtures::send('PUT', '/console/profile', $data, from: '/console/profile');
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('changes the languages and the number at once', function (): void {
    ($this->own)(['languages' => ['ar', 'bn'], 'contact_phone' => '01812345678'])->assertStatus(303);

    expect($this->doctor->refresh()->only(['languages', 'contact_phone']))->toBe(['languages' => ['bn', 'ar'], 'contact_phone' => '+8801812345678'])
        ->and(ApplyFixtures::props('/console/profile', 'console/profile/edit')['own'])->toBe(['languages' => ['bn', 'ar'], 'contactPhone' => '+8801812345678'])
        ->and(ApplyFixtures::logText('doctor.profile_updated'))->toContain('languages')->not->toContain('1812345678');
    ($this->own)(['languages' => ['bn', 'ar'], 'contact_phone' => '01812345678']);
    expect(AccessFixtures::audits('doctor.profile_updated'))->toHaveCount(1);
});

it('checks both and says no word about what was typed', function (array $data, string $field): void {
    ($this->own)($data)->assertStatus(303);

    expect(array_keys(ApplyFixtures::errors()))->toBe([$field])->and(session()->has('_old_input'))->toBeFalse()
        ->and($this->doctor->refresh()->contact_phone)->toBe('+8801711111111');
})->with([
    [['languages' => [], 'contact_phone' => null], 'languages'],
    [['languages' => ['bn'], 'contact_phone' => '12345'], 'contact_phone'],
]);

it('lets a new text wait, and keeps the live one', function (): void {
    ApplyFixtures::templates('staff.doctor_application_waiting');
    $lead = AccessFixtures::staff(['ML']);

    ($this->change)(['bio_en' => 'The new text.'])->assertStatus(303);

    $page = ApplyFixtures::props('/console/profile', 'console/profile/edit');
    expect($page['live'])->toMatchArray(['bioBn' => 'পুরোনো লেখা', 'bioEn' => 'The old text.'])
        ->and($page['pending'])->toBe(['bioBn' => 'পুরোনো লেখা', 'bioEn' => 'The new text.', 'photoUrl' => null, 'submittedAt' => '2027-01-15T06:00:00Z'])
        ->and($this->doctor->refresh()->bio_en)->toBe('The old text.')
        ->and(AccessFixtures::notices($lead, 'staff.doctor_application_waiting'))->toBe(1);
});

it('tells an emptied text from one that was not touched', function (): void {
    ($this->change)(['bio_en' => ''])->assertStatus(303);

    expect($this->doctor->refresh()->only(['pending_bio_bn', 'pending_bio_en']))->toBe(['pending_bio_bn' => 'পুরোনো লেখা', 'pending_bio_en' => null]);
});

it('refuses a change that changes nothing', function (): void {
    ($this->change)(['bio_bn' => 'পুরোনো লেখা', 'bio_en' => 'The old text.'])->assertStatus(303);

    expect(ApplyFixtures::errors())->toBe(['form' => ApplyFixtures::words('nothing_changed')])
        ->and($this->doctor->refresh()->pending_submitted_at)->toBeNull();
});

it('lets a new photo wait where only the owner and a reviewer see it', function (): void {
    $live = ApplyFixtures::stored($this->doctor, ObjectPath::doctorPhoto($this->doctor->id), ApplyFixtures::picture(), 'image/jpeg');
    Doctor::query()->whereKey($this->doctor->id)->update(['photo_file_id' => $live->id]);

    ($this->change)(['photo' => ApplyFixtures::upload(ApplyFixtures::picture(seed: 7))])->assertStatus(303);

    $doctor = $this->doctor->refresh();
    $page = ApplyFixtures::props('/console/profile', 'console/profile/edit');
    expect($doctor->photo_file_id)->toBe($live->id)
        ->and($doctor->pending_photo_file_id)->not->toBeNull()
        ->and($page['pending']['photoUrl'])->toContain($doctor->pending_photo_file_id)
        ->and($page['live']['photoUrl'])->toContain($live->id);
    $this->get($page['pending']['photoUrl'])->assertOk();
    ApplyFixtures::signIn(ApplyFixtures::doctor());
    $this->get($page['pending']['photoUrl'])->assertNotFound();
});

it('keeps the photo that waits when a later change brings none', function (): void {
    ($this->change)(['photo' => ApplyFixtures::upload(ApplyFixtures::picture(seed: 7))]);
    $photoId = $this->doctor->refresh()->pending_photo_file_id;
    $files = StoredFile::query()->get();
    $this->clock->advance('1 minute');

    ($this->change)(['bio_en' => 'A text as well.'])->assertStatus(303);

    expect(ApplyFixtures::errors())->toBe([])
        ->and($this->doctor->refresh()->only(['pending_photo_file_id', 'pending_bio_en']))->toBe(['pending_photo_file_id' => $photoId, 'pending_bio_en' => 'A text as well.'])
        ->and($this->doctor->pending_submitted_at?->toIso8601ZuluString())->toBe('2027-01-15T06:01:00Z')
        ->and($files)->toHaveCount(2)
        ->and($files->every(fn (StoredFile $file): bool => ApplyFixtures::objectExists($file)))->toBeTrue();
});

it('keeps the text that waits when a later change names only the photo', function (): void {
    ($this->change)(['bio_en' => 'The new text.']);

    ($this->change)(['photo' => ApplyFixtures::upload(ApplyFixtures::picture(seed: 7))])->assertStatus(303);

    expect($this->doctor->refresh()->pending_bio_en)->toBe('The new text.')->and($this->doctor->pending_photo_file_id)->not->toBeNull();
});

it('puts a new photo in the place of the one that waits, and takes one away when asked', function (array $data): void {
    ($this->change)(['bio_en' => 'The new text.', 'photo' => ApplyFixtures::upload(ApplyFixtures::picture(seed: 7))]);
    $old = $this->doctor->refresh()->pending_photo_file_id;
    $files = StoredFile::query()->get();

    ($this->change)(isset($data['photo']) ? ['photo' => ApplyFixtures::upload(ApplyFixtures::picture(seed: 8))] : $data)->assertStatus(303);

    $doctor = $this->doctor->refresh();
    expect(ApplyFixtures::errors())->toBe([])
        ->and($doctor->pending_photo_file_id === null)->toBe(! isset($data['photo']))
        ->and($doctor->pending_photo_file_id)->not->toBe($old)
        ->and($doctor->pending_bio_en)->toBe('The new text.')
        ->and($files)->toHaveCount(2)
        ->and($files->filter(fn (StoredFile $file): bool => ApplyFixtures::objectExists($file))->all())->toBe([]);
})->with(['a new one' => [['photo' => true]], 'taken away' => [['remove_photo' => true]]]);

it('leaves nothing waiting once the photo is taken away and the texts are those of now', function (): void {
    ApplyFixtures::templates('staff.doctor_application_waiting');
    $lead = AccessFixtures::staff(['ML']);
    ($this->change)(['photo' => ApplyFixtures::upload(ApplyFixtures::picture(seed: 7))]);

    ($this->change)(['remove_photo' => true])->assertStatus(303);

    expect(ApplyFixtures::errors())->toBe([])
        ->and($this->doctor->refresh()->only(['pending_photo_file_id', 'pending_bio_bn', 'pending_bio_en', 'pending_submitted_at']))
        ->toBe(['pending_photo_file_id' => null, 'pending_bio_bn' => null, 'pending_bio_en' => null, 'pending_submitted_at' => null])
        ->and(ApplyFixtures::props('/console/profile', 'console/profile/edit')['pending'])->toBeNull()
        ->and(AccessFixtures::notices($lead, 'staff.doctor_application_waiting'))->toBe(1);
});

it('refuses to send again what waits already', function (): void {
    ($this->change)(['bio_en' => 'The new text.']);
    $this->clock->advance('1 minute');

    ($this->change)(['bio_en' => 'The new text.'])->assertStatus(303);

    expect(ApplyFixtures::errors())->toBe(['form' => ApplyFixtures::words('nothing_changed')])
        ->and($this->doctor->refresh()->pending_submitted_at?->toIso8601ZuluString())->toBe('2027-01-15T06:00:00Z');
});

it('keeps nothing of a photo it refuses', function (): void {
    ($this->change)(['bio_en' => 'New.', 'photo' => ApplyFixtures::upload(ApplyFixtures::heic(), 'me.heic')])->assertStatus(303);

    expect(ApplyFixtures::errors())->toBe(['photo' => ApplyFixtures::words('file_heic')])
        ->and($this->doctor->refresh()->pending_submitted_at)->toBeNull()
        ->and(StoredFile::query()->count())->toBe(0);
});

it('takes the name, the BMDC number and every other column from nobody', function (): void {
    ($this->change)(['bio_en' => 'New.', 'name' => 'Sample Else', 'bmdc_number' => 'SAMPLE-1', 'status' => 'left']);
    ($this->own)(['languages' => ['bn'], 'contact_phone' => null, 'full_name' => 'Sample Else', 'is_hidden' => true]);

    expect($this->doctor->refresh()->only(['full_name', 'bmdc_number', 'status', 'is_hidden']))
        ->toBe(['full_name' => $this->doctor->full_name, 'bmdc_number' => $this->doctor->bmdc_number, 'status' => 'approved', 'is_hidden' => false])
        ->and($this->doctor->full_name)->not->toBe('Sample Else');
});
