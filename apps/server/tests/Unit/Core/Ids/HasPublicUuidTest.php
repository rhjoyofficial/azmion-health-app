<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\Fixtures\Core\KitNote;

it('makes UUIDv7 keys that are strings and not incrementing', function (): void {
    $note = new KitNote;
    $id = $note->newUniqueId();

    expect(Str::isUuid($id))->toBeTrue()
        ->and($id[14])->toBe('7')
        ->and($note->getKeyType())->toBe('string')
        ->and($note->getIncrementing())->toBeFalse();
});

it('makes keys that sort in creation order', function (): void {
    $ids = array_map(fn (): string => (new KitNote)->newUniqueId(), range(1, 50));
    $sorted = $ids;
    sort($sorted);

    expect($sorted)->toBe($ids);
});

it('puts the visibility scope in brackets before the id lookup', function (): void {
    $user = (new User)->forceFill(['id' => (string) Str::uuid7()]);
    Auth::setUser($user);
    $id = (string) Str::uuid7();

    $query = (new KitNote)->resolveRouteBindingQuery(new KitNote, $id);

    expect($query->toSql())
        ->toBe('select * from "kit_notes" where ("owner_id" = ? or "is_public" = ?) and "id" = ?')
        ->and($query->getBindings())->toBe([$user->id, true, $id]);
});

it('scopes a guest too, through the model\'s own guest rule', function (): void {
    $query = (new KitNote)->resolveRouteBindingQuery(new KitNote, (string) Str::uuid7());

    expect($query->toSql())->toBe('select * from "kit_notes" where (false) and "id" = ?');
});

it('answers not found for an id that is not a uuid, before any query', function (string $bad): void {
    (new KitNote)->resolveRouteBindingQuery(new KitNote, $bad);
})->with(['1', 'abc', "' or 1=1 --", '0190a6b2-0000-7000-8000'])->throws(ModelNotFoundException::class);
