<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Application\UploadCredential;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Support\CredentialUpload;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;
use Tests\Support\SettingsFixtures;

/*
 * A doctor who works here adds a picture to a document that waits (group A's UploadCredential) while a reviewer has the document
 * open. What the reviewer did not see is never accepted: the decision carries the version of the document, and a new page
 * is a new version. RED until UploadCredential moves that version (wp/11-a2-uploads). Runs against the test buckets.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    ReviewFixtures::templates('doctor.credential_renewal_verified', 'staff.doctor_application_waiting');
    $this->reviewer = AccessFixtures::actor(['ML']);
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('refuses a decision from a page without the picture that came later, and shows the document anew', function (): void {
    $doctor = ReviewFixtures::doctor();
    $send = fn (int $seed, ?string $addTo = null): DoctorCredential => app(UploadCredential::class)->toProfile($doctor->user,
        new CredentialUpload('degree_certificate', [ApplyFixtures::upload(ApplyFixtures::picture(seed: $seed))], addTo: $addTo));
    $paper = $send(1);
    $url = "/admin/doctors/{$doctor->id}?tab=credentials";
    $rowNow = fn (): array => collect(ReviewPages::open($this, $url, 'admin/doctors/show')['credentials']['credentials'])->firstWhere('id', $paper->id);
    $seen = $rowNow();
    expect($seen['files'])->toHaveCount(1);
    $send(2, $paper->id);

    $input = ['decision' => 'verified', 'issued_on' => null, 'note' => null, 'reason' => null];
    $answer = $this->withHeaders(SettingsFixtures::inertia(url($url)))->post($seen['decide']['url'], [...$input, 'version' => $seen['version']]);
    $this->flushHeaders();

    $answer->assertStatus(409)->assertHeader('X-Inertia-Redirect', url($url))->assertJsonPath('code', 'stale_write');
    expect($paper->refresh()->only(['status', 'verified_by', 'check_note']))->toBe(['status' => 'pending', 'verified_by' => null, 'check_note' => null])
        ->and(AccessFixtures::audits('doctor_credential.decided'))->toBe([])
        ->and(ReviewFixtures::notices($doctor->user_id))->toBe([]);
    // The page the browser is sent back to: it says so, and has both pictures and the new version.
    expect(ReviewPages::visit($this, $url)->json('props.errors'))->toHaveKey('stale_write');
    $now = $rowNow();
    expect($now['files'])->toHaveCount(2)->and($now['version'])->not->toBe($seen['version']);

    ReviewPages::send($this, 'POST', $now['decide']['url'], [...$input, 'version' => $now['version']])->assertSessionHasNoErrors();
    expect($paper->refresh()->status)->toBe('verified');
});
