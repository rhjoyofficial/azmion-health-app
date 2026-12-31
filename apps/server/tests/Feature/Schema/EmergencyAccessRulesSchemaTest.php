<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Models\EmergencyAccess;
use Illuminate\Support\Facades\DB;

/* Migration 019035 (plan-WP-19 decision 23, CR-19-05): nobody reviews what they opened, a note goes with the review, and both are kept. */

it('refuses the review of the opener, and a note without a review', function (): void {
    $access = EmergencyAccess::factory()->create();
    $review = ['reviewed_by' => $access->user_id, 'reviewed_at' => now(), 'review_outcome' => 'justified'];

    schemaRefuses(fn () => EmergencyAccess::query()->whereKey($access->id)->update($review), 'emergency_accesses_not_opener_check');
    schemaRefuses(fn () => $access->update(['review_note_enc' => 'Nobody has looked at it']), 'emergency_accesses_review_note_check');
});

it('keeps a review and its note as they were written, and the note encrypted', function (): void {
    $access = EmergencyAccess::factory()->create();
    $access->update(['reviewed_by' => User::factory()->create()->id, 'reviewed_at' => now(), 'review_outcome' => 'justified', 'review_note_enc' => 'The reason fits.']);

    expect((string) DB::table('emergency_accesses')->where('id', $access->id)->value('review_note_enc'))->not->toContain('reason')
        ->and($access->fresh()?->review_note_enc)->toBe('The reason fits.');
    schemaRefuses(fn () => $access->update(['review_note_enc' => 'Something else']), 'emergency_accesses.review_note_enc is set once');
    schemaRefuses(fn () => $access->update(['expires_at' => now()->addDay()]), 'append-only table emergency_accesses');
});

it('finds the open window of a login by its index', function (): void {
    $index = DB::table('pg_indexes')->where('tablename', 'emergency_accesses')->pluck('indexdef', 'indexname')->all();

    expect($index['emergency_accesses_window_index'] ?? '')->toContain('(user_id, person_id, expires_at DESC)')->and($index)->not->toHaveKey('emergency_accesses_user_id_index');
});
