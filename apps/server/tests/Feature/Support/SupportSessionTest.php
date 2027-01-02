<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/* A refused form of the support pages leaves no word about an illness in the session: Laravel flashes the input of a refused form, all but `dontFlash`. */

it('keeps no word of a message, a question or an answer after a refused form', function (string $field): void {
    Route::post('support-session-probe', fn () => request()->validate(['version' => 'integer']))->middleware('web');

    $this->post('support-session-probe', [$field => 'I have HIV', 'version' => 'v1'])->assertSessionHasErrors('version');

    expect(session('_old_input'))->toBe(['version' => 'v1'])
        ->and(json_encode(session()->all()))->not->toContain('HIV');
})->with(['body', 'question', 'answer', 'note']);
