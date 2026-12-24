<?php

declare(strict_types=1);

use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultRight;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\VaultFixtures;

/* plan-WP-18 decision 28: the first lock of every Action that writes a row of a person. The races stand with each Action. */

beforeEach(function (): void {
    VaultFixtures::boot();
});

it('forgets the answer given before, so the right is asked again under the lock', function (): void {
    [$owner, $person] = VaultFixtures::visitor('own');
    $access = app(VaultAccess::class);
    $lock = app(PersonRow::class);
    expect($access->basis($owner, $person->id, VaultRight::Upload))->not->toBeNull();

    // Written beside this request, which still believes its first answer.
    DB::table('persons')->where('id', $person->id)->update(['deleted_at' => now()]);
    expect($access->basis($owner, $person->id, VaultRight::Upload))->not->toBeNull();

    $lock->lock($person->id);

    expect($access->basis($owner, $person->id, VaultRight::Upload))->toBeNull();
});

it('changes nothing on the row, and answers 404 for nobody', function (): void {
    [, $person] = VaultFixtures::visitor('own');
    $before = (array) DB::table('persons')->where('id', $person->id)->first();

    app(PersonRow::class)->lock($person->id);

    expect((array) DB::table('persons')->where('id', $person->id)->first())->toBe($before)
        ->and(fn () => app(PersonRow::class)->lock((string) Str::uuid7()))->toThrow(NotFoundHttpException::class);
});
