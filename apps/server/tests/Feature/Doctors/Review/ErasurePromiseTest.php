<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Doctors\Jobs\PruneDoctorDraftsJob;
use App\Modules\Doctors\Jobs\PruneRejectedApplicationsJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplicationErasureFixtures as Erasing;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;

/*
 * The day on the review page is the day the application goes (plan-WP-11 decision 11, release condition M8): read from the
 * page as the reviewer reads it, then the real night jobs. The evening before it is there, that morning it is gone.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    ReviewFixtures::templates(Erasing::KEPT, Erasing::FILES_LEFT);
    ReviewFixtures::setting('doctors.reapply_after_days', 30);
    ReviewFixtures::setting('retention.doctor_applications.rejected_days', 180);
    ReviewFixtures::setting('retention.doctor_applications.max_keep_years', 2);
    $this->reviewer = AccessFixtures::actor(['ML']);
    $this->doctor = ReviewFixtures::application();
    $this->url = "/admin/doctor-applications/{$this->doctor->id}";
    $this->postJson("{$this->url}/decision", ['decision' => 'reject', 'checklist' => [], 'credentials' => [], 'reason' => 'not clear',
        'version' => ReviewFixtures::version('doctors', $this->doctor->id)])->assertStatus(303);
});

/** The night jobs of this Dhaka day, at 03:50; the reviewer signs in again after it. */
function wp11m8_night(string $day): void
{
    test()->clock->set(DhakaTime::fromDhaka("{$day} 03:50:00"));
    app(Partitions::class)->ensureAll();
    app()->call([new PruneDoctorDraftsJob, 'handle']);
    app()->call([new PruneRejectedApplicationsJob, 'handle']);
    AccessFixtures::signIn(test()->reviewer);
}

/** @return array<string, mixed> the days as the page has them */
function wp11m8_page(): array
{
    return ReviewPages::open(test(), test()->url, 'admin/doctor-applications/show')['retention'];
}

/** The day the reader sees: the page writes it in Dhaka time. */
function wp11m8_day(): string
{
    return DhakaTime::date(CarbonImmutable::parse(wp11m8_page()['eraseAfter']));
}

function wp11m8_dayBefore(string $day): string
{
    return CarbonImmutable::parse($day, 'UTC')->subDay()->format('Y-m-d');
}

it('erases on the day the page shows and not the day before', function (?string $chosen): void {
    if ($chosen !== null) {
        $page = ReviewPages::open($this, $this->url, 'admin/doctor-applications/show');
        ReviewPages::send($this, 'PUT', $page['retention']['save']['url'], ['version' => $page['version'], 'erase_after' => $chosen, 'reapply_allowed_from' => null, 'reason' => 'agreed by phone'])
            ->assertStatus(303)->assertSessionHasNoErrors();
    }
    $day = wp11m8_day();
    expect($day)->toBe($chosen ?? '2027-07-14');

    wp11m8_night(wp11m8_dayBefore($day));
    expect(Erasing::isErased($this->doctor))->toBeFalse()
        ->and(wp11m8_page()['notErasedYet'])->toBeFalse();

    wp11m8_night($day);
    expect(Erasing::isErased($this->doctor))->toBeTrue();
    ReviewPages::visit($this, $this->url)->assertNotFound();
})->with(['the setting' => [null], 'a later day somebody chose' => ['2028-03-01'], 'an earlier one' => ['2027-04-01']]);

it('says that it cannot be erased yet once the day is there and a hold stops it, and never why', function (): void {
    $patient = Erasing::patientWithTheNumberOf($this->doctor->user);
    LegalHold::factory()->create(['person_id' => DB::table('persons')->where('user_id', $patient->id)->value('id'), 'reason' => 'MARKER-HOLD-REASON of a court']);
    $day = wp11m8_day();

    // Before the day nothing is said: the hold is no business of this page.
    expect(wp11m8_page()['notErasedYet'])->toBeFalse();

    wp11m8_night($day);

    expect(Erasing::isErased($this->doctor))->toBeFalse()
        ->and(wp11m8_page()['notErasedYet'])->toBeTrue();
    $answer = (string) ReviewPages::visit($this, $this->url)->getContent();
    expect($answer)->not->toContain('MARKER-HOLD-REASON')->not->toContain($patient->id)->not->toContain('legal_hold');
});

it('says the same when the job failed and the day is over', function (): void {
    $day = wp11m8_day();
    $this->clock->set(DhakaTime::fromDhaka("{$day} 12:00:00")->addDay());
    app(Partitions::class)->ensureAll();
    AccessFixtures::signIn($this->reviewer);

    expect(wp11m8_page()['notErasedYet'])->toBeTrue();
});
