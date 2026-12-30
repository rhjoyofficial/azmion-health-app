<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataMap;
use App\Modules\Calls\DataRights\CallSection;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-16, data rights: PersonDataMapTest lets a row wait for its work package, so it stays green while nobody handles the calls. Here
 * they are handled, and the database itself is asked which tables hang on a consult.
 */

/** WP-16b: the recordings come with their own section, and with it these lines go. */
const RIGHTS16_WAITS_FOR_16B = ['recording_access_logs.user_id'];

/** Tables that hang on a consult or on a room, name no person, and that nobody handles yet: who will do it. */
const RIGHTS16_OF_OTHERS = [
    'recordings' => 'WP-16b: the section of the recordings, with the years of retention.recordings',
    'recording_tracks' => 'WP-16b: goes with its recording',
    'recording_replays' => 'WP-16b: goes with its recording',
    'recording_requests' => 'WP-16b: goes with its recording',
    'quality_reviews' => 'WP-16b: the review of a recorded consult',
    'referrals' => 'WP-12c: nothing writes them before a doctor can propose one',
    'consult_notes' => 'WP-19: the notes of the doctor, written on the console',
    'ai_jobs' => 'WP-20: the listening of the AI, nothing writes it yet',
    'transcript_segments' => 'WP-20: what was said, nothing writes it yet',
    'ai_live_prompts' => 'WP-20: nothing writes it yet',
];

it('handles every row of the calls, and leaves only the recordings for WP-16b', function (): void {
    $rows = array_filter(app(PersonDataMap::class)->rows(), fn (array $row): bool => $row['owner_wp'] === 'WP-16');
    $now = array_diff_key($rows, array_flip(RIGHTS16_WAITS_FOR_16B));
    $section = app(CallSection::class);

    expect(array_keys($now))->toContain('consults.person_id', 'call_messages.sender_user_id', 'call_participants.user_id', 'call_invites.invited_user_id', 'call_invites.phone_hash', 'call_invites.phone_last3')
        ->and(array_keys(array_filter($now, fn (array $row): bool => ! $row['implemented'])))->toBe([])
        ->and(array_values(array_diff(array_map(fn (string $column): string => explode('.', $column)[0], array_keys($now)), $section->tables())))->toBe([])
        ->and(array_values(array_filter(array_unique(array_column($now, 'export')), fn (string $export): bool => $export !== CallSection::KEY && ! str_starts_with($export, 'none: '))))->toBe([])
        // The day the recordings are handled, their line above goes.
        ->and(array_keys(array_filter(array_intersect_key($rows, array_flip(RIGHTS16_WAITS_FOR_16B)), fn (array $row): bool => $row['implemented'])))->toBe([]);
});

it('finds the person of an invitation by the consult and by the number of their login', function (): void {
    foreach (['call_invites.phone_hash', 'call_invites.phone_last3'] as $column) {
        expect(app(PersonDataMap::class)->foundThrough($column))->toEqualCanonicalizing(['consults.person_id', 'users.phone_hash']);
    }
});

it('knows every table that hangs on a consult: with a row in the map, named by the section, or here with a reason', function (): void {
    $keys = DB::select("SELECT DISTINCT k.conrelid::regclass::text AS child, k.confrelid::regclass::text AS parent FROM pg_constraint k
        WHERE k.contype = 'f' AND k.connamespace = current_schema()::regnamespace AND k.conrelid <> k.confrelid
        AND NOT EXISTS (SELECT 1 FROM pg_class c WHERE c.oid = k.conrelid AND c.relispartition)");
    // A foreign key is not everything: the minutes of the line and a few older tables name the consult or its room without one.
    $without = array_column(DB::select("SELECT DISTINCT c.relname AS child FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid
        WHERE c.relnamespace = current_schema()::regnamespace AND c.relkind IN ('r', 'p') AND NOT c.relispartition AND NOT a.attisdropped
          AND a.attname ~ '(^|_)(consult|call_session|call_participant)_id$'"), 'child');
    // Down from the consult through the tables of a call and of its recording, not through a booking or a paper that has its own owner.
    $inside = ['consults'];
    do {
        $before = count($inside);
        foreach ($keys as $key) {
            $parent = (string) data_get($key, 'parent');
            if (in_array($parent, $inside, true) && preg_match('/\A(call|consult|recording)/', $child = (string) data_get($key, 'child')) === 1 && ! in_array($child, $inside, true)) {
                $inside[] = $child;
            }
        }
    } while (count($inside) > $before);
    $byKey = array_map(fn (object $key): string => (string) data_get($key, 'child'), array_filter($keys, fn (object $key): bool => in_array((string) data_get($key, 'parent'), $inside, true)));
    $hanging = array_values(array_unique([...$byKey, ...$without]));
    $mapped = array_map(fn (string $column): string => explode('.', $column)[0], array_keys(app(PersonDataMap::class)->rows()));
    $named = array_keys(CallSection::STAYS_WITH_THE_CONSULT);

    expect($hanging)->toContain('call_sessions', 'call_rings', 'call_drops', 'call_quality_stats')
        ->and(array_values(array_diff($hanging, $mapped, $named, array_keys(RIGHTS16_OF_OTHERS))))->toBe([])
        // No line that says something about nothing.
        ->and(array_values(array_diff([...$named, ...array_keys(RIGHTS16_OF_OTHERS)], $hanging)))->toBe([])
        ->and(array_values(array_intersect($named, [...$mapped, ...array_keys(RIGHTS16_OF_OTHERS)])))->toBe([])
        ->and(array_filter(RIGHTS16_OF_OTHERS, fn (string $who): bool => preg_match('/\AWP-\d{2}[a-c]?: \S/', $who) !== 1))->toBe([]);
});
