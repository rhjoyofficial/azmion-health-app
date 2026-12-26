<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Models\User;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;

/*
 * Review of the uploads, finding 4: a repeated answer holds what the first one held (a title, links to pictures), but not its
 * headers. So every repeated answer says for itself that nothing on the way may keep it.
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    Route::middleware(['auth', Idempotency::class])->group(function (): void {
        Route::post('/_test/no-store/json', fn () => response()->json(['title' => 'HIV test'], 201)->header('Cache-Control', 'no-store'));
        Route::post('/_test/no-store/plain-json', fn () => response()->json(['ok' => true]));
        Route::post('/_test/no-store/empty', fn () => new Response('', 204));
    });
    $this->actingAs(User::factory()->create());
});

it('marks every repeated answer no-store, and changes nothing else', function (string $route, int $status): void {
    $post = fn () => $this->postJson("/_test/no-store/{$route}", ['a' => 1], ['Idempotency-Key' => '0193b3a0-7c4e-7a1b-9c3d-0000000000f4']);
    $first = $post()->assertStatus($status)->assertHeaderMissing(Idempotency::REPLAYED_HEADER);

    $again = $post()->assertStatus($status)->assertHeader(Idempotency::REPLAYED_HEADER, 'true');

    expect((string) $again->headers->get('Cache-Control'))->toContain('no-store')
        ->and($again->getContent())->toBe($first->getContent())
        ->and($again->headers->get('Content-Type'))->toBe($route === 'empty' ? null : 'application/json');
    if ($route !== 'json') {
        expect((string) $first->headers->get('Cache-Control'))->not->toContain('no-store'); // the first answer is the handler's own
    }
})->with(['a kept secret' => ['json', 201], 'an answer without the header' => ['plain-json', 200], 'an answer without a body' => ['empty', 204]]);
