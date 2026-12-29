<?php

declare(strict_types=1);

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use Illuminate\Support\Str;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;

/*
 * Browser walk L1: a form in an old tab, sent after the application was handed in elsewhere, ended on a bare 404 page. It
 * brings the doctor to the page that says where the application stands, with one sentence, and still changes nothing.
 */

beforeEach(function (): void {
    ApplyFixtures::boot();
    $this->doctor = ApplyFixtures::applicant();
    $this->paper = ApplyFixtures::paper($this->doctor);
    ApplyFixtures::signIn($this->doctor);
    $this->close = fn (string $status = 'applied') => Doctor::query()->whereKey($this->doctor->id)
        ->update(['status' => $status, 'submitted_at' => '2027-01-15 05:00:00+00', 'is_bookable' => false]);
});

dataset('wp11r6 forms of an old tab', [
    'who the doctor is' => ['PUT', 'profile', []],
    'the degrees' => ['PUT', 'qualifications', ['qualifications' => []]],
    'the specialities' => ['PUT', 'specialities', ['specialities' => [], 'primary' => '']],
    'the photo' => ['POST', 'photo', []],
    'a document' => ['POST', 'credentials', []],
    'the last step' => ['POST', 'submit', ['consent' => true, 'consent_version' => 1]],
    'the deletion' => ['POST', 'withdraw', ['pin' => FactorsFixtures::PIN]],
]);

it('goes to where the application stands and says that nothing was saved', function (string $method, string $part, array $data): void {
    ($this->close)();
    $before = $this->doctor->refresh()->getAttributes();

    ApplyFixtures::send($method, "/console/application/{$part}", $data, ['Idempotency-Key' => (string) Str::uuid()])
        ->assertStatus(303)->assertRedirect('/console/application');

    expect(ApplyFixtures::errors())->toBe(['form' => ApplyFixtures::words('application_not_open')])
        ->and($this->doctor->refresh()->getAttributes())->toBe($before);
    $next = ApplyFixtures::page('/console/application')->assertOk();
    expect($next->json('component'))->toBe('console/application/status')
        ->and($next->json('props.errors.form'))->toBe(ApplyFixtures::words('application_not_open'));
})->with('wp11r6 forms of an old tab');

it('does so for the removal of a document too, which stays', function (): void {
    ($this->close)();

    ApplyFixtures::send('DELETE', "/console/application/credentials/{$this->paper->id}")->assertStatus(303)->assertRedirect('/console/application');

    expect(DoctorCredential::query()->whereKey($this->paper->id)->exists())->toBeTrue();
});

it('has words of its own in both languages', function (): void {
    foreach (['en', 'bn'] as $locale) {
        expect(__('doctors.problem.application_not_open', [], $locale))->not->toBe('doctors.problem.application_not_open');
    }
});

it('keeps the 404 while the application is open, for a login without one, and for whoever asks for JSON', function (): void {
    $foreign = ApplyFixtures::paper(ApplyFixtures::applicant());
    ApplyFixtures::send('DELETE', "/console/application/credentials/{$foreign->id}")->assertNotFound();

    ($this->close)();
    $this->putJson('/console/application/profile', [])->assertNotFound();

    ApplyFixtures::signIn(FactorsFixtures::user([], kind: 'doctor'));
    ApplyFixtures::send('PUT', '/console/application/profile', [])->assertNotFound();
});
