<?php

declare(strict_types=1);

use App\Core\Notify\TemplateRenderer;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;

/*
 * The notices of the health videos (plan-WP-23 decision 28): in the app only, with general words. None holds a title, a reason, a
 * note or the name of a person, because a notice stands on a locked screen.
 */

const VIDEO_NOTICES = ['doctor.video_ready', 'doctor.video_failed', 'doctor.video_approved', 'doctor.video_sent_back', 'doctor.video_taken_off', 'staff.video_waiting', 'staff.video_reported'];

beforeEach(function (): void {
    AccessFixtures::boot();
    (new NotificationTemplateSeeder)->run();
});

it('has each notice in Bangla and in English, in the app only, with no value in it', function (string $key): void {
    $rows = DB::table('notification_templates')->where('key', $key)->get();
    expect($rows->pluck('locale')->sort()->values()->all())->toBe(['bn', 'en'])
        ->and($rows->pluck('channel')->unique()->values()->all())->toBe(['in_app'])
        ->and($rows->pluck('status')->unique()->values()->all())->toBe(['published']);

    foreach ($rows as $row) {
        expect(app(TemplateRenderer::class)->placeholders("{$row->title} {$row->body}"))->toBe([])
            ->and(preg_match('/\p{Bengali}/u', (string) $row->title) === 1)->toBe($row->locale === 'bn')
            ->and(preg_match('/\p{Bengali}/u', (string) $row->body) === 1)->toBe($row->locale === 'bn')
            ->and("{$row->title} {$row->body}")->not->toMatch('~https?:|/console/|/admin/|[\x{2013}\x{2014}]~u');
    }
})->with(VIDEO_NOTICES);

it('holds no notice of a video that is not in the list above', function (): void {
    expect(DB::table('notification_templates')->where('key', 'like', '%.video\_%')->distinct()->orderBy('key')->pluck('key')->all())
        ->toEqualCanonicalizing(VIDEO_NOTICES);
});
