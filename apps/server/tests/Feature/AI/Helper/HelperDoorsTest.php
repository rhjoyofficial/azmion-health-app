<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as FoundRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\HelperScene;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * A walk through every door of the helper, on the website and for the apps, as somebody it is not for (plan-WP-21 decision 21). The doors
 * come from the routes: a new one is walked through without being written down here. OfficeDoorsTest looks at the code of the same doors.
 */

/** @return array<string, FoundRoute> */
function doors21(): array
{
    return collect(Route::getRoutes()->getRoutes())->filter(fn (FoundRoute $route): bool => preg_match('~^(app/helper|api/v1/helper)(/|$)~', $route->uri()) === 1)
        ->keyBy(fn (FoundRoute $route): string => (string) $route->getName())->all();
}

/** One door with a body that every door understands, so that a 404 is about the person and never about what was sent. */
function throughDoor21(HelperScene $scene, FoundRoute $route, User $as, string $talkId, string $personId, string $lineId): int
{
    $method = $route->methods()[0];
    $path = '/'.str_replace('{talk}', $talkId, $route->uri());
    $body = ['person' => $personId, 'person_id' => $personId, 'text' => 'Hello', 'clientKey' => (string) Str::uuid7(), 'client_key' => (string) Str::uuid7(), 'lines' => [$lineId]];
    app()->forgetScopedInstances();
    if (str_starts_with($path, '/api/')) {
        return PeopleFixtures::api($method, $path.($method === 'GET' ? "?person_id={$personId}" : ''), $method === 'GET' ? [] : $body,
            ['Authorization' => 'Bearer '.FlowsFixtures::bareToken($as, ['app:patient'])])->status();
    }

    return $route->getName() === 'app.helper.page' ? $scene->page($as, "{$path}?person={$personId}")->status()
        : $scene->call($method, Str::after($path, '/app/helper/'), $method === 'GET' ? [] : $body, $as)->status();
}

it('is a 404 at every door for a stranger and for a caregiver without the leave to act, and changes nothing', function (): void {
    $scene = HelperScene::signedUp();
    $talkId = $scene->open();
    $scene->say('Can I stop taking my tablets?');
    $lineId = (string) AiChatMessage::query()->where('role', 'user')->sole()->id;
    [$stranger] = BookingFixtures::signedUp();
    $reads = BookingFixtures::caregiver($scene->person, ['bookings', 'consults']);
    $stands = fn (): array => [DB::table('ai_chat_sessions')->count(), DB::table('ai_chat_messages')->count(), DB::table('doctor_chats')->count(), AiChatSession::query()->findOrFail($talkId)->closed_at];
    $before = $stands();

    foreach ([$stranger, $reads] as $as) {
        $answers = array_map(fn (FoundRoute $route): int => throughDoor21($scene, $route, $as, $talkId, $scene->person->id, $lineId), doors21());
        expect($answers)->toBe(array_fill_keys(array_keys(doors21()), 404))->and(count($answers))->toBeGreaterThanOrEqual(12);
    }
    expect($stands())->toBe($before);
});

it('finds the same doors open for whoever wrote the talk', function (): void {
    $scene = HelperScene::signedUp();
    foreach (doors21() as $name => $route) {
        DB::table('ai_chat_sessions')->update(['closed_at' => now()]);
        $talkId = $scene->open();
        $scene->say('Can I stop taking my tablets?');
        $lineId = (string) AiChatMessage::query()->where('session_id', $talkId)->where('role', 'user')->sole()->id;

        expect(throughDoor21($scene, $route, $scene->user, $talkId, $scene->person->id, $lineId))->not->toBeIn([401, 403, 404, 419, 500], $name);
    }
});
