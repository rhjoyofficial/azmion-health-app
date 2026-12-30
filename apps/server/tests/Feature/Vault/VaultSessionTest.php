<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
 * A refused form of the vault leaves nothing about a paper in the session (plan-WP-18 trap 17; props review 18a, L5): Laravel
 * flashes the input of a failed Form Request, all but the names of `dontFlash`.
 */

it('keeps no title, date or kind of a paper after a refused change', function (): void {
    Route::patch('vault-session-probe', fn () => request()->validate(['occurred_on' => 'date|before:2000-01-01']))->middleware('web');

    $this->patch('vault-session-probe', [
        'title' => 'HIV test of March', 'kind' => 'report', 'occurred_on' => '2098-12-31', 'version' => 'v1',
    ])->assertSessionHasErrors('occurred_on');

    expect(session('_old_input'))->toBe(['version' => 'v1'])
        ->and(json_encode(session()->all()))->not->toContain('HIV');
});

it('keeps no measured number and no report after a refused form of values', function (): void {
    Route::post('vault-session-probe', fn () => request()->validate(['source' => 'in:nothing']))->middleware('web');

    $this->post('vault-session-probe', [
        'source' => 'report', 'vault_item_id' => '0195b3c6-7f00-7000-8000-00000000dead', 'values' => [['type_id' => 't', 'number' => '31.25', 'observed_at' => '2027-01-15T11:30']],
    ])->assertSessionHasErrors('source');

    expect(session('_old_input'))->toBe(['source' => 'report'])
        ->and(json_encode(session()->all()))->not->toContain('31.25');
});

it('keeps no search word after a refused search, should a builder ever merge it into the request (props review R2, N2)', function (): void {
    Route::get('vault-session-probe', function (): array {
        request()->merge(['search' => 'HIV']);

        return request()->validate(['search' => 'min:20']);
    })->middleware('web');

    $this->get('vault-session-probe')->assertSessionHasErrors('search');

    expect(session('_old_input'))->toBeEmpty()
        ->and(json_encode(session('_old_input')))->not->toContain('HIV');
});
