<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Fixtures\Core\KitNote;
use Tests\Fixtures\Core\KitNotePolicy;

beforeEach(function (): void {
    KitNote::createTable();
    Gate::policy(KitNote::class, KitNotePolicy::class);

    Route::middleware(SubstituteBindings::class)
        ->get('/api/v1/_kit/notes/{note}', fn (KitNote $note) => ['id' => $note->id]);
    Route::middleware([SubstituteBindings::class, 'can:view,note'])
        ->get('/api/v1/_kit/guarded-notes/{note}', fn (KitNote $note) => ['id' => $note->id]);

    $this->me = User::factory()->create();
    $this->other = User::factory()->create();
    $this->mine = KitNote::create(['owner_id' => $this->me->id, 'person_id' => (string) Str::uuid7()]);
    $this->theirs = KitNote::create(['owner_id' => $this->other->id, 'person_id' => (string) Str::uuid7()]);
    $this->public = KitNote::create(['owner_id' => $this->other->id, 'person_id' => (string) Str::uuid7(), 'is_public' => true]);
});

it('stores a UUIDv7 key made by the app', function (): void {
    expect(Str::isUuid($this->mine->id))->toBeTrue()
        ->and($this->mine->id[14])->toBe('7')
        ->and(KitNote::query()->whereKey($this->mine->id)->exists())->toBeTrue();
});

it('finds my own record', function (): void {
    $this->actingAs($this->me)
        ->getJson("/api/v1/_kit/notes/{$this->mine->id}")
        ->assertOk()
        ->assertExactJson(['id' => $this->mine->id]);
});

it('answers 404, never 403, for another user\'s record', function (): void {
    $this->actingAs($this->me)
        ->getJson("/api/v1/_kit/notes/{$this->theirs->id}")
        ->assertNotFound();
});

it('never hands back my record when I ask for someone else\'s id (scope stays in brackets)', function (): void {
    // Without brackets the SQL would read: owner = me OR (public AND id = theirs), and return MY note.
    $response = $this->actingAs($this->me)->getJson("/api/v1/_kit/notes/{$this->theirs->id}");

    $response->assertNotFound();
    expect($response->json('id'))->toBeNull();
});

it('answers 404 for a guest, for an unknown id and for a malformed id', function (): void {
    $this->getJson("/api/v1/_kit/notes/{$this->mine->id}")->assertNotFound();

    $this->actingAs($this->me);
    $this->getJson('/api/v1/_kit/notes/'.Str::uuid7())->assertNotFound();
    $this->getJson('/api/v1/_kit/notes/12345')->assertNotFound();
    $this->getJson('/api/v1/_kit/notes/not-a-uuid')->assertNotFound();
});

it('finds a record the model scope makes visible to others', function (): void {
    $this->actingAs($this->me)
        ->getJson("/api/v1/_kit/notes/{$this->public->id}")
        ->assertOk();
});

it('answers 404 when the binding finds the record but the policy refuses it', function (): void {
    $this->actingAs($this->me)->getJson("/api/v1/_kit/guarded-notes/{$this->public->id}")->assertNotFound();
    $this->actingAs($this->me)->getJson("/api/v1/_kit/guarded-notes/{$this->theirs->id}")->assertNotFound();
    $this->actingAs($this->me)->getJson("/api/v1/_kit/guarded-notes/{$this->mine->id}")->assertOk();
});

it('gives lists the same rule through the scope', function (): void {
    $ids = KitNote::query()->visibleTo($this->me)->pluck('id')->all();

    expect($ids)->toEqualCanonicalizing([$this->mine->id, $this->public->id]);
});
