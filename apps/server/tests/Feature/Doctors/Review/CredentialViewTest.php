<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Modules\Doctors\Models\DoctorCredential;
use Carbon\CarbonImmutable;
use Database\Factories\Doctors\DoctorCredentialFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;

/*
 * A reviewer opens a document through the real routes (plan-WP-11 decision 14, R9 H3 and L3, R13): the link of the page while
 * a review is open, a reason afterwards, one line in the log before the first byte, and bytes a browser never shows by itself.
 * The order inside is held by CredentialFileAnswerTest; here are the routes, the page and the header.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->reviewer = AccessFixtures::actor(['ML']);
    $this->doctor = ReviewFixtures::application('under_review');
    $this->paper = DoctorCredential::query()->where('doctor_id', $this->doctor->id)->where('type', 'degree_certificate')->sole();
});

afterEach(fn () => ReviewPages::sweep());

/** @return list<array<string, mixed>> the files of the degree, as the page of the application sends them */
function wp11b_files(): array
{
    $page = ReviewPages::open(test(), '/admin/doctor-applications/'.test()->doctor->id, 'admin/doctor-applications/show');

    return collect($page['credentials'])->firstWhere('typeCode', 'degree_certificate')['files'];
}

function wp11b_views(): array
{
    return AccessFixtures::audits('doctor_credential.viewed');
}

it('gives a link for each page of a document that waits, and the bytes only through it', function (): void {
    $picture = ReviewPages::file($this->paper);
    $pdf = ReviewPages::file($this->paper, ReviewPages::PDF, 'application/pdf', 2, 3);
    [$one, $two] = wp11b_files();

    expect([$one['kind'], $one['pageCount'], $one['askLink'], $one['sizeBytes']])->toBe(['picture', null, null, strlen(ReviewPages::PNG)])
        ->and([$two['kind'], $two['pageCount'], $two['askLink']])->toBe(['pdf', 3, null])
        // Nothing is opened by looking at the page.
        ->and(wp11b_views())->toBe([]);

    $answer = $this->get($two['link'])->assertOk();
    expect($answer->streamedContent())->toBe(ReviewPages::PDF)
        ->and($answer->headers->get('Content-Disposition'))->toStartWith('attachment')->not->toContain('MARKER')
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($answer->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox")
        ->and(array_map(fn (object $row): array => [$row->subject_id, json_decode($row->after, true), $row->reason], wp11b_views()))->toBe([[$this->paper->id, ['file_ids' => [$pdf->id]], null]]);

    // The bare address, a link of another file, a link that is over.
    $this->get("/admin/doctors/credential-files/{$picture->id}")->assertNotFound();
    $this->get(str_replace($pdf->id, $picture->id, $two['link']))->assertNotFound();
    $this->clock->set(CarbonImmutable::parse('2027-01-15 07:30:00', 'UTC'));
    AccessFixtures::signIn($this->reviewer);
    $this->get($two['link'])->assertNotFound();
    expect(wp11b_views())->toHaveCount(1);
});

it('sends a PDF as bytes, not as a PDF a browser would open (R13)', function (): void {
    ReviewPages::file($this->paper, ReviewPages::PDF, 'application/pdf', 1, 1);

    expect($this->get(wp11b_files()[0]['link'])->assertOk()->headers->get('Content-Type'))->toBe('application/octet-stream');
});

it('asks why once the review is over, keeps the reason out of the address and writes it into the log', function (string $doctor, string $credential): void {
    $file = ReviewPages::file($this->paper);
    $before = wp11b_files()[0]['link'];
    DB::table('doctor_credentials')->where('id', $this->paper->id)->update($credential === 'pending' ? ['status' => 'pending']
        : ['status' => $credential, 'verified_by' => $this->reviewer->id, 'verified_at' => '2027-01-15 06:00:00+00', 'check_note' => 'x']);
    DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => $doctor]);

    [$shown] = wp11b_files();
    expect($shown['link'])->toBeNull()
        ->and($shown['askLink'])->toBe(url("/admin/doctors/credential-files/{$file->id}/link"));
    // The link of an hour ago died with the review.
    $this->get((string) $before)->assertNotFound();

    $this->postJson($shown['askLink'], ['reason' => '  '])->assertUnprocessable()->assertJsonStructure(['errors' => ['reason']]);
    $url = (string) $this->postJson($shown['askLink'], ['reason' => 'the board asks'])->assertOk()->assertHeader('Cache-Control')->json('url');
    expect($url)->not->toContain('board')
        ->and(urldecode($url))->not->toContain('the board asks');

    $this->get($url)->assertOk();
    expect(array_column(wp11b_views(), 'reason'))->toBe(['the board asks']);

    // The link is this reviewer's: a colleague types an own reason.
    AccessFixtures::actor(['ML']);
    $this->get($url)->assertNotFound();
})->with([
    'a rejected application' => ['rejected', 'pending'],
    'one that must be changed' => ['changes_requested', 'pending'],
    'a judged document' => ['under_review', 'rejected'],
]);

it('is not there for whoever may open the page of the doctor and not the documents', function (string $role): void {
    $file = ReviewPages::file($this->paper);
    $link = (string) wp11b_files()[0]['link'];
    AccessFixtures::actor([$role]);

    $this->get($link)->assertForbidden();
    $this->postJson("/admin/doctors/credential-files/{$file->id}/link", ['reason' => 'x'])->assertForbidden();
    expect(wp11b_views())->toBe([]);
})->with(['OPS', 'FIN']);

it('is not there for a file of an application that was not sent, of no doctor, or of nothing', function (): void {
    $draft = ReviewFixtures::application('draft');
    $file = ReviewPages::file(DoctorCredential::query()->where('doctor_id', $draft->id)->where('type', 'nid')->sole());
    $foreign = StoredFile::query()->findOrFail(DoctorCredentialFactory::sampleFileId());

    foreach ([$file->id, $foreign->id, fake()->uuid()] as $id) {
        $this->postJson("/admin/doctors/credential-files/{$id}/link", ['reason' => 'x'])->assertNotFound();
        $this->get("/admin/doctors/credential-files/{$id}")->assertNotFound();
    }
    expect(wp11b_views())->toBe([]);
});
