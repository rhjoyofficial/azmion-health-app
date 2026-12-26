<?php

declare(strict_types=1);

use App\Modules\Education\Models\HealthVideoTopic;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * The topics of the videos (plan-WP-23 decision 12): made and changed by the marketing content role, never deleted, and their key is
 * the word in a public address for good.
 */

beforeEach(function (): void {
    VideoFixtures::boot();
    VideoFixtures::onAdmin('ADM');
    $this->topic = HealthVideoTopic::factory()->create(['sort' => 5]);
});

/** @param array<string, mixed> $over @return array<string, mixed> */
function topicBody(array $over = []): array
{
    return [...['key' => 'child_health', 'name_bn' => 'শিশুর স্বাস্থ্য', 'name_en' => 'Child health', 'sort' => 3], ...$over];
}

/** @return array<string, mixed> */
function topicRow(string $key): array
{
    return array_column(VideoVisits::open('/admin/videos/topics', 'admin/videos/topics')['topics'], null, 'key')[$key];
}

it('makes a topic that can be chosen at once, and shows all in their order', function (): void {
    VideoFixtures::send('POST', '/admin/videos/topics', topicBody())->assertStatus(303);

    $made = HealthVideoTopic::query()->where('key', 'child_health')->sole();
    expect($made->is_active)->toBeTrue()->and(VideoVisits::audits($made->id))->toBe(['video_topic.created'])
        ->and(array_column(VideoVisits::open('/admin/videos/topics', 'admin/videos/topics')['topics'], 'key'))->toBe(['child_health', $this->topic->key]);
    // Pressed twice from two tabs: the word is taken.
    VideoFixtures::send('POST', '/admin/videos/topics', topicBody())->assertStatus(422)
        ->assertJsonPath('errors.key.0', 'This word is already used by another topic. Choose another one.');
});

it('refuses a word that is no part of an address, and names that are none', function (array $over, string $field): void {
    VideoFixtures::send('POST', '/admin/videos/topics', topicBody($over))->assertStatus(422)->assertJsonStructure(['errors' => [$field]]);
    expect(HealthVideoTopic::query()->count())->toBe(1);
})->with([
    [['key' => 'Child Health'], 'key'], [['key' => '1child'], 'key'], [['key' => "chi\nld"], 'key'], [['key' => str_repeat('a', 65)], 'key'],
    'the word of the samples' => [['key' => 'sample_child'], 'key'], [['name_bn' => ' '], 'name_bn'], [['name_en' => "a\u{0}b"], 'name_en'],
    [['name_en' => str_repeat('a', 121)], 'name_en'], [['sort' => -1], 'sort'], [['sort' => 40_000], 'sort'], [['sort' => 'x'], 'sort'],
]);

it('says why a word cannot be the word in the address, in words of the page', function (string $key, string $words): void {
    VideoFixtures::send('POST', '/admin/videos/topics', topicBody(['key' => $key]))->assertStatus(422)
        ->assertJsonPath('errors.key', [__("admin_videos.topic.{$words}", locale: 'en')]);
})->with([['sample_child', 'key_sample'], ['Child Health', 'key_error'], ['1child', 'key_error']]);

it('refuses a name another topic has, without looking at case and spaces, and names every field that has one', function (array $over, array $fields): void {
    $this->topic->update(['name_bn' => 'শিশুর স্বাস্থ্য', 'name_en' => 'Child health']);
    $taken = array_fill_keys($fields, [__('admin_videos.topic.name_taken', locale: 'en')]);
    $names = [...['name_bn' => 'অন্য নাম', 'name_en' => 'Another name'], ...$over];
    expect(VideoFixtures::send('POST', '/admin/videos/topics', topicBody($names))->assertStatus(422)->json('errors'))->toBe($taken);

    $other = HealthVideoTopic::factory()->create();
    $row = topicRow($other->key);
    $body = [...$names, 'sort' => 1, 'is_active' => true, 'version' => $row['version']];
    expect(VideoFixtures::send('PATCH', $row['save'], $body)->assertStatus(422)->json('errors'))->toBe($taken)
        ->and($other->refresh()->only(['name_bn', 'name_en']))->not->toBe($names)
        ->and(HealthVideoTopic::query()->count())->toBe(2)->and(VideoVisits::audits($other->id))->toBe([]);
})->with([
    'the English one' => [['name_en' => 'child  HEALTH'], ['name_en']], 'without a space' => [['name_en' => 'Childhealth'], ['name_en']],
    'the Bangla one' => [['name_bn' => 'শিশুর  স্বাস্থ্য'], ['name_bn']], 'both' => [['name_bn' => 'শিশুর স্বাস্থ্য', 'name_en' => 'Child health'], ['name_bn', 'name_en']],
]);

it('lets a topic keep its own names, also written another way', function (): void {
    $this->topic->update(['name_bn' => 'শিশুর স্বাস্থ্য', 'name_en' => 'Child health']);
    $row = topicRow($this->topic->key);
    VideoFixtures::send('PATCH', $row['save'], ['name_bn' => 'শিশুর স্বাস্থ্য', 'name_en' => 'Child Health', 'sort' => 7, 'is_active' => true, 'version' => $row['version']])->assertStatus(303);
    expect($this->topic->refresh()->name_en)->toBe('Child Health');
});

it('changes names, place and switch, never the key, and refuses an old page', function (): void {
    $row = topicRow($this->topic->key);
    $body = ['name_bn' => 'নতুন', 'name_en' => 'New', 'sort' => 9, 'is_active' => false, 'key' => 'another_key', 'version' => $row['version']];
    VideoFixtures::send('PATCH', $row['save'], $body)->assertStatus(303);

    $this->topic->refresh();
    expect($this->topic->only(['name_bn', 'name_en', 'sort', 'is_active', 'key']))->toBe(['name_bn' => 'নতুন', 'name_en' => 'New', 'sort' => 9, 'is_active' => false, 'key' => $row['key']])
        ->and(VideoVisits::audits($this->topic->id))->toBe(['video_topic.changed']);
    VideoFixtures::send('PATCH', $row['save'], [...$body, 'name_en' => 'Older'])->assertStatus(409)->assertJsonPath('code', 'stale_write');
    expect($this->topic->refresh()->name_en)->toBe('New');
});

it('counts the videos staff may read, never the unsent ones of a doctor', function (): void {
    $doctor = VideoFixtures::doctor();
    foreach (['ready', 'published', 'rejected'] as $state) {
        VideoFixtures::video($doctor, $state, ['topic_id' => $this->topic->id]);
    }
    VideoFixtures::company('draft', ['topic_id' => $this->topic->id]);
    expect(topicRow($this->topic->key)['videos'])->toBe(3);
});

it('is closed to who may not change topics', function (): void {
    $save = topicRow($this->topic->key)['save'];
    VideoFixtures::onAdmin('OPS');
    VideoVisits::visit('/admin/videos/topics')->assertForbidden();
    VideoFixtures::send('POST', '/admin/videos/topics', topicBody())->assertForbidden();
    VideoFixtures::send('PATCH', $save, ['name_en' => 'New'])->assertForbidden();
    expect(HealthVideoTopic::query()->count())->toBe(1);
});
