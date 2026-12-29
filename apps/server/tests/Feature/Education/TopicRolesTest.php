<?php

declare(strict_types=1);

use App\Modules\Education\Models\HealthVideoTopic;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * Who may change the topics of the videos (spec/03, M16 "Manage topics and video settings"): the content editor and the admin.
 * The medical lead holds the same key, but by the note of the matrix for the safety text only, and that is a setting.
 */

beforeEach(function (): void {
    VideoFixtures::boot();
    $this->topic = HealthVideoTopic::factory()->create();
});

/** @return list<int> what the three calls answer: the page, a new topic, a change */
function topicRoleAnswers(HealthVideoTopic $topic, string ...$roles): array
{
    VideoFixtures::onAdmin(...$roles);

    return [
        VideoVisits::visit('/admin/videos/topics')->getStatusCode(),
        VideoFixtures::send('POST', '/admin/videos/topics', ['key' => 'child_health', 'name_bn' => 'শিশু', 'name_en' => 'Child', 'sort' => 1])->getStatusCode(),
        VideoFixtures::send('PATCH', "/admin/videos/topics/{$topic->id}", ['name_en' => 'New'])->getStatusCode(),
    ];
}

it('lets the content editor and the admin in', function (string ...$roles): void {
    expect(topicRoleAnswers($this->topic, ...$roles))->toBe([200, 303, 422])
        ->and(VideoVisits::open('/admin/videos', 'admin/videos/index')['topicsHref'])->not->toBeNull();
})->with([['CE'], ['ADM'], 'a medical lead who is a content editor too' => ['ML', 'CE']]);

it('lets nobody else in, the medical lead neither', function (string $role): void {
    expect(topicRoleAnswers($this->topic, $role))->toBe([403, 403, 403])
        ->and(HealthVideoTopic::query()->count())->toBe(1);
})->with(['ML', 'OPS', 'FIN', 'APR']);

it('shows the medical lead no way to the topics', function (): void {
    VideoFixtures::onAdmin('ML');
    expect(VideoVisits::open('/admin/videos', 'admin/videos/index')['topicsHref'])->toBeNull();
});
