<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataRegistry;
use App\Modules\Education\Models\HealthVideoReport;
use Tests\Support\VideoFixtures;

/* What a login gets out of its own data (plan-WP-23 decision 30). */

beforeEach(fn () => VideoFixtures::boot());

function videoDataOf(string $userId): array
{
    foreach (app(PersonDataRegistry::class)->userSections() as $section) {
        if ($section->key() === 'education.videos') {
            return $section->exportForUser($userId);
        }
    }

    return ['no such section'];
}

it('gives a doctor the own videos with the promises, and everybody the own reports, without a name of the staff', function (): void {
    $doctor = VideoFixtures::doctor();
    $video = VideoFixtures::approved($doctor, over: ['title' => 'Sample: fever']);
    VideoFixtures::approved(VideoFixtures::doctor());
    $report = HealthVideoReport::factory()->create(['video_id' => $video->id, 'reason' => 'other', 'note' => 'Too loud']);

    $own = videoDataOf(VideoFixtures::login($doctor)->id);
    expect(array_column($own['videos'], 'title'))->toBe(['Sample: fever'])->and($own['reports'])->toBe([])
        ->and($own['videos'][0])->toHaveKeys(['description', 'state', 'language', 'published_at', 'promised_at']);

    $sent = videoDataOf($report->reporter_user_id);
    expect($sent['videos'])->toBe([])->and($sent['reports'])->toHaveCount(1)
        ->and($sent['reports'][0]['note'])->toBe('Too loud')->and($sent['reports'][0])->not->toHaveKeys(['handled_by', 'action_note']);
});

it('says nothing for a login with neither', function (): void {
    expect(videoDataOf(VideoFixtures::onAdmin('OPS')->id))->toBe([]);
});
