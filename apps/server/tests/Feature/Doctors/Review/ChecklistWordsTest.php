<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Modules\Doctors\Models\DoctorApprovalReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;

/*
 * Browser walk L3: the checklist of a review was English on the Bangla page too, and its first item ended with "(Sample)".
 * The items that come with the product are shown in the language of the page; an item an admin wrote is shown as written.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    $this->reviewer = AccessFixtures::staff(['ML'], 'Reviewer One');
    AccessFixtures::signIn($this->reviewer);
    $this->doctor = ReviewFixtures::application();
    $this->url = "/admin/doctor-applications/{$this->doctor->id}";
    $this->items = fn (): array => array_column(ReviewPages::open($this, $this->url, 'admin/doctor-applications/show')['checklist'], 'text');
});

it('has no sample mark in the list that comes with the product', function (): void {
    expect(implode(' ', app(SettingsService::class)->fresh('doctors.approval_checklist')))->not->toContain('Sample');
});

it('shows the items in the language of the page and takes the same ticks', function (): void {
    app()->setLocale('en');
    $this->reviewer->forceFill(['locale' => 'en'])->save();
    $english = ($this->items)();
    $this->reviewer->forceFill(['locale' => 'bn'])->save();
    $bangla = ($this->items)();

    expect($english)->toHaveCount(6)
        ->and($bangla)->toHaveCount(6)
        ->and(implode(' ', $english))->not->toMatch('/[\x{0980}-\x{09FF}]|Sample|doctors_admin\./u');
    foreach ($bangla as $text) {
        expect($text)->toMatch('/[\x{0980}-\x{09FF}]/u');
    }
    expect(array_column(ReviewPages::open($this, $this->url, 'admin/doctor-applications/show')['checklist'], 'key'))->toBe(ReviewFixtures::ticks());
});

it('shows an item an admin wrote as it was written', function (): void {
    ReviewFixtures::setting('doctors.approval_checklist', ['register opened', 'NID seen']);

    expect(($this->items)()[0])->toBe('register opened');
});

it('shows an old decision in the language of the page and keeps what was stored', function (): void {
    DB::table('doctor_approval_reviews')->insert([
        'id' => (string) Str::uuid7(), 'doctor_id' => $this->doctor->id, 'reviewer_id' => $this->reviewer->id, 'decision' => 'request_changes',
        'reason' => 'Send it again', 'decided_at' => '2027-01-14 06:00:00+00',
        'checklist' => json_encode(['items' => [
            ['key' => 'a', 'text' => 'BMDC number checked (Sample)', 'is_ticked' => true], ['key' => 'b', 'text' => 'my own question', 'is_ticked' => false],
        ]], JSON_THROW_ON_ERROR),
    ]);
    $this->reviewer->forceFill(['locale' => 'bn'])->save();

    $shown = ReviewPages::open($this, $this->url, 'admin/doctor-applications/show')['reviews'][0]['checklist'];

    expect($shown[0]['text'])->toMatch('/[\x{0980}-\x{09FF}]/u')->not->toContain('Sample')
        ->and($shown[1])->toBe(['text' => 'my own question', 'isTicked' => false])
        ->and(DoctorApprovalReview::query()->sole()->checklist['items'][0]['text'])->toBe('BMDC number checked (Sample)');
});
