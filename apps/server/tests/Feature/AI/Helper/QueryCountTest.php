<?php

declare(strict_types=1);

use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Support\Helper\Talks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\HelperScene;

uses(RefreshDatabase::class);

/* What a talk costs to read does not grow with it (plan-WP-21, "Tests"): as many queries for 5 lines as for 500, and 50 lines on a page. */

it('reads a talk of 500 lines with as many queries as one of 5', function (): void {
    $scene = HelperScene::signedUp();
    $scene->open();
    $lines = static function (int $many) use ($scene): void {
        $talk = AiChatSession::query()->findOrFail($scene->talkId);
        for ($i = 0; $i < $many; $i++) {
            app(Talks::class)->write($talk, ['role' => 'user', 'body_enc' => "Line {$i}", 'refused' => false]);
        }
    };
    $count = static function () use ($scene): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $scene->call('GET', "talks/{$scene->talkId}")->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $lines(5);
    $count();
    $few = $count();
    $lines(495);
    $many = $count();
    $shown = $scene->call('GET', "talks/{$scene->talkId}");

    expect($many)->toBe($few)->and($shown->json('lines'))->toHaveCount(50)->and($shown->json('hasMore'))->toBeTrue()
        ->and($shown->json('lines.49.text'))->toBe('Line 494');
});
