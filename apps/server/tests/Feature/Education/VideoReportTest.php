<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\AccessFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * Reports about a health video (plan-WP-23 decision 23): they take nothing off by themselves, they count people, and nobody ever reads
 * who sent one. One answer covers all open reports of a video.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
    $this->video = VideoFixtures::approved($this->doctor);
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

function reportSend(HealthVideo $video, string $reason = 'wrong_information', ?string $note = null): int
{
    return VideoFixtures::send('POST', "/app/videos/{$video->id}/reports", ['reason' => $reason, 'note' => $note])->getStatusCode();
}

/** An open report of somebody. */
function reportOf(HealthVideo $video, string $reason = 'wrong_information', ?string $note = null, ?string $at = null): HealthVideoReport
{
    return HealthVideoReport::factory()->create(['video_id' => $video->id, 'reason' => $reason, 'note' => $note, ...($at === null ? [] : ['created_at' => $at])]);
}

/** @return list<array<string, mixed>> the rows of the page of the staff */
function reportRows(string $query = ''): array
{
    return VideoVisits::open("/admin/videos/reports{$query}", 'admin/videos/reports')['videos']['data'];
}

/** @param array<string, mixed> $over */
function reportAnswer(HealthVideo $video, array $over = []): int
{
    $row = array_values(array_filter(reportRows(), fn (array $row): bool => str_contains($row['href'], $video->id)))[0] ?? ['version' => 'none'];

    return VideoFixtures::send('POST', "/admin/videos/{$video->id}/reports/answer", ['answer' => 'dismissed', 'reason' => null, 'person_shown' => false, 'version' => $row['version'], ...$over])->getStatusCode();
}

it('takes a report with its reason and note, one open one for each person and video, and takes nothing off', function (): void {
    $patient = VideoFixtures::onApp();
    expect(reportSend($this->video, 'unsafe_advice', '  Take it with honey?  '))->toBe(204);
    $row = HealthVideoReport::query()->sole();
    expect($row->only(['video_id', 'reporter_user_id', 'reason', 'note', 'status']))
        ->toBe(['video_id' => $this->video->id, 'reporter_user_id' => $patient->id, 'reason' => 'unsafe_advice', 'note' => 'Take it with honey?', 'status' => 'open']);

    $again = VideoFixtures::send('POST', "/app/videos/{$this->video->id}/reports", ['reason' => 'other', 'note' => 'more'])->assertStatus(409);
    expect($again->json('code'))->toBe('already_reported')->and(HealthVideoReport::query()->count())->toBe(1)
        ->and($this->video->refresh()->status)->toBe('published');

    // Answered: this person may report the video again.
    $row->update(['status' => 'dismissed', 'handled_by' => AccessFixtures::staff()->id, 'handled_at' => $this->clock->now()]);
    expect(reportSend($this->video))->toBe(204);
});

it('refuses a reason that is none, a long note and a video that is not shown', function (): void {
    VideoFixtures::onApp();
    expect(reportSend($this->video, 'boring'))->toBe(422)
        ->and(reportSend($this->video, 'other', str_repeat('x', 501)))->toBe(422)
        ->and(reportSend(VideoFixtures::video($this->doctor, 'in_review')))->toBe(404)
        ->and(HealthVideoReport::query()->count())->toBe(0);
});

it('writes nowhere but in its own table who sent it: not in the audit and not in a notice', function (): void {
    AccessFixtures::staff(['ML']);
    $patient = VideoFixtures::onApp();
    reportSend($this->video, 'person_shown', 'My neighbour is in it');

    expect(DB::table('audit_logs')->where('subject_id', $this->video->id)->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'like', 'video.report%')->count())->toBe(0)
        ->and(DB::table('notifications')->where('template_key', 'staff.video_reported')->get()->toJson())->not->toContain($patient->id)->not->toContain('neighbour');
});

it('tells the staff at once about a person who is shown and about unsafe advice, once for each reason, and never the doctor of the video', function (): void {
    $lead = AccessFixtures::staff(['ML']);
    $editor = AccessFixtures::staff(['CE']);
    // The doctor of the video also holds a staff login, with the same BMDC number.
    $self = AccessFixtures::staff(['ML'], 'The doctor', bmdc: $this->doctor->bmdc_number);
    $told = fn (User $user): int => AccessFixtures::notices($user, 'staff.video_reported');

    VideoFixtures::onApp();
    reportSend($this->video, 'offensive');
    expect($told($lead))->toBe(0);
    VideoFixtures::onApp();
    reportSend($this->video, 'person_shown');
    VideoFixtures::onApp();
    reportSend($this->video, 'person_shown');
    expect([$told($lead), $told($editor), $told($self)])->toBe([1, 0, 0]);

    $company = VideoFixtures::company('published');
    VideoFixtures::onApp();
    reportSend($company, 'unsafe_advice');
    expect([$told($lead), $told($editor), $told($self)])->toBe([2, 1, 1]);
});

it('shows one line for each video: different people, the reasons, the serious ones first, and no name', function (): void {
    $calm = VideoFixtures::approved($this->doctor, over: ['title' => 'Sample: calm']);
    foreach (range(1, 3) as $ignored) {
        reportOf($calm, 'offensive', at: '2027-01-12 05:00:00+00');
    }
    $first = reportOf($this->video, 'person_shown', 'It is my neighbour');
    $answered = reportOf($this->video, 'other');
    $answered->update(['status' => 'dismissed', 'handled_by' => AccessFixtures::staff()->id, 'handled_at' => $this->clock->now()]);
    // The same person said something else before, and that was answered.
    HealthVideoReport::factory()->create(['video_id' => $this->video->id, 'reporter_user_id' => $answered->reporter_user_id, 'reason' => 'unsafe_advice']);
    $names = DB::table('users')->whereIn('id', HealthVideoReport::query()->pluck('reporter_user_id'))->pluck('id')->all();
    VideoFixtures::onAdmin('ML');
    $rows = reportRows();

    expect(array_column($rows, 'title'))->toBe([$this->video->title, 'Sample: calm'])
        ->and([$rows[0]['people'], $rows[1]['people']])->toBe([2, 3])
        ->and($rows[0]['reasons'])->toBe([['reason' => 'person_shown', 'count' => 1], ['reason' => 'unsafe_advice', 'count' => 1]])
        ->and(array_column($rows[0]['notes'], 'note'))->toBe(['It is my neighbour'])
        ->and($rows[0]['isUrgent'])->toBeTrue()->and($rows[1]['isUrgent'])->toBeFalse();
    foreach ([...$names, $first->id] as $id) {
        expect(json_encode($rows, JSON_THROW_ON_ERROR))->not->toContain($id);
    }
});

it('gives the notes only to who may answer, and never of an own video', function (): void {
    reportOf($this->video, 'unsafe_advice', 'A secret note');
    $company = VideoFixtures::company('published');
    reportOf($company, 'other', 'About the company');
    $byHref = fn (HealthVideo $video): array => array_values(array_filter(reportRows(), fn (array $row): bool => str_contains($row['href'], $video->id)))[0];

    // A content editor answers for company videos only.
    VideoFixtures::onAdmin('CE');
    expect($byHref($this->video)['notes'])->toBeNull()->and($byHref($this->video)['answer'])->toBeNull()
        ->and($byHref($this->video)['people'])->toBe(1)
        ->and($byHref($company)['notes'])->toHaveCount(1)->and($byHref($company)['answer'])->not->toBeNull();

    $self = AccessFixtures::staff(['ML'], 'The doctor', bmdc: $this->doctor->bmdc_number);
    AccessFixtures::signIn($self, false);
    $own = $byHref($this->video);
    expect([$own['isOwn'], $own['notes'], $own['answer'], $own['people'], $own['reasons']])->toBe([true, null, null, null, []]);
    $answer = VideoFixtures::send('POST', "/admin/videos/{$this->video->id}/reports/answer", ['answer' => 'dismissed', 'person_shown' => false, 'version' => 'x'])->assertForbidden();
    expect($answer->json('code'))->toBe('own_video');
});

it('dismisses all open reports of a video at once, and the video stays', function (): void {
    reportOf($this->video);
    reportOf($this->video, 'other');
    $other = reportOf(VideoFixtures::approved($this->doctor));
    $lead = VideoFixtures::onAdmin('ML');

    expect(reportAnswer($this->video))->toBe(303);
    $rows = HealthVideoReport::query()->where('video_id', $this->video->id)->get();
    expect($rows->pluck('status')->unique()->all())->toBe(['dismissed'])
        ->and($rows->pluck('handled_by')->unique()->all())->toBe([$lead->id])
        ->and($other->refresh()->status)->toBe('open')
        ->and($this->video->refresh()->status)->toBe('published')
        ->and(VideoVisits::audits($this->video->id))->toBe(['video.reports_answered'])
        ->and(reportAnswer($this->video))->toBe(409);
});

it('takes the video off with the answer, in one step, and tells the doctor only the reason', function (): void {
    reportOf($this->video, 'person_shown', 'It is my neighbour');
    VideoFixtures::onAdmin('ML');

    expect(reportAnswer($this->video, ['answer' => 'actioned']))->toBe(422)
        ->and(reportAnswer($this->video, ['answer' => 'actioned', 'reason' => 'The advice is out of date', 'person_shown' => true]))->toBe(303);
    $this->video->refresh();
    expect($this->video->status)->toBe('unpublished')
        ->and($this->video->unpublish_reason)->toBe('The advice is out of date')
        ->and($this->video->person_shown_at)->not->toBeNull()
        ->and(HealthVideoReport::query()->sole()->status)->toBe('actioned')
        ->and(AccessFixtures::notices(VideoFixtures::login($this->doctor), 'doctor.video_taken_off'))->toBe(1)
        ->and(VideoVisits::audits($this->video->id))->toContain('video.unpublished', 'video.reports_answered');
});

it('answers the reports of a video that came off already', function (): void {
    reportOf($this->video);
    VideoFixtures::onAdmin('ML');
    VideoFixtures::send('POST', "/admin/videos/{$this->video->id}/unpublish", ['reason' => 'Out of date', 'person_shown' => false])->assertStatus(303);

    expect(reportAnswer($this->video, ['answer' => 'actioned', 'reason' => 'Taken off before']))->toBe(303)
        ->and(HealthVideoReport::query()->sole()->status)->toBe('actioned')
        ->and($this->video->refresh()->unpublish_reason)->toBe('Out of date');
});

it('closes no report that nobody has read: a new one since the page was opened is a refusal', function (): void {
    reportOf($this->video);
    VideoFixtures::onAdmin('ML');
    $version = reportRows()[0]['version'];
    reportOf($this->video, 'unsafe_advice');

    VideoFixtures::send('POST', "/admin/videos/{$this->video->id}/reports/answer", ['answer' => 'dismissed', 'person_shown' => false, 'version' => $version])->assertStatus(409);
    expect(HealthVideoReport::query()->where('status', 'open')->count())->toBe(2);
});

it('leads page after page, and says in the menu how many videos have open reports', function (): void {
    foreach (range(1, 21) as $ignored) {
        reportOf(VideoFixtures::company('published'));
    }
    VideoFixtures::onAdmin('ML');
    expect(reportRows())->toHaveCount(20)->and(reportRows('?page=2'))->toHaveCount(1)
        ->and(VideoVisits::visit('/admin')->json('props.menuCounts.video-reports'))->toBe(21);
    test()->get('/admin/videos/reports?page=0', ['Accept' => 'application/json'])->assertStatus(422);
});

it('lets no patient answer and no staff login without the key read them', function (): void {
    VideoFixtures::onAdmin('OPS');
    test()->get('/admin/videos/reports')->assertForbidden();
    test()->actingAs(FlowsFixtures::patient());
    expect(VideoFixtures::send('POST', "/admin/videos/{$this->video->id}/reports/answer", [])->getStatusCode())->toBeIn([302, 303, 401, 403]);
});
