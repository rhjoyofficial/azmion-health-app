<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\AiServiceFake;
use Tests\Support\HelperScene;

uses(RefreshDatabase::class);

/* `rate_limits.ai_helper`, counted after the words of a danger were read (plan-WP-21 decision 4). */

beforeEach(function (): void {
    $this->scene = HelperScene::signedUp();
    HelperScene::sortsNothing();
});

it('stops the third question of an hour, and names 999 and the time to wait', function (): void {
    AiServiceFake::setting('rate_limits.ai_helper', ['hour' => 2, 'day' => 10]);
    $this->scene->say('One')->assertCreated();
    $this->scene->say('Two')->assertCreated();
    $no = $this->scene->say('Three')->assertStatus(429)->json();

    expect([$no['code'], $no['emergencyNumber']])->toBe(['helper_wait', '999'])->and($no['retryAfter'])->toBeGreaterThan(0)->and(HelperScene::stored())->toBe(4);
});

it('counts the day for itself, and the same press only once', function (): void {
    AiServiceFake::setting('rate_limits.ai_helper', ['hour' => 10, 'day' => 2]);
    $key = (string) Str::uuid7();
    foreach (range(1, 4) as $try) {
        $this->scene->say('One', $key)->assertCreated();
    }
    $this->scene->say('Two')->assertCreated();
    $this->scene->say('Three')->assertStatus(429);
});

it('keeps no flood of warnings: over the limit a known danger is answered and not stored again', function (): void {
    AiServiceFake::setting('rate_limits.ai_helper', ['hour' => 1, 'day' => 1]);
    $this->scene->say(HelperScene::DANGER)->assertCreated();
    $sent = $this->scene->say(HelperScene::DANGER)->assertCreated()->json();

    expect([$sent['isDanger'], $sent['isKept'], $sent['talk']['help']['number']])->toBe([true, false, '999'])->and(HelperScene::stored())->toBe(2);
});
