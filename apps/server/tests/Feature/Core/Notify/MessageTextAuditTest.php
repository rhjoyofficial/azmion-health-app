<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Core\Notify\Models\NotificationTemplate;
use Illuminate\Support\Facades\DB;
use Tests\Support\MessageFixtures;

/*
 * The audit log of the message texts (plan-WP-15 decision 19): it says which text it was, so a reader needs no other table; the words
 * themselves never stand in it, whoever hands them over and whatever happened to the text.
 */

beforeEach(function (): void {
    MessageFixtures::boot();
});

it('says in clear which text it was, and never its words, on create, change, publish and restore', function (string $action): void {
    $text = NotificationTemplate::query()->where(['key' => 'booking.doctor_new', 'channel' => 'email', 'locale' => 'en'])->sole();
    $words = ['title' => 'Xylophone quartz', 'body' => 'Marmalade on Monday.'];
    app(AuditLogger::class)->audit($action, $text, before: $words, after: ['key' => $text->key, 'channel' => 'email', 'locale' => 'en', 'version' => 2, ...$words]);
    $line = DB::table('audit_logs')->where('action', $action)->sole();
    $after = json_decode((string) $line->after, true);

    expect([$after['key'], $after['channel'], $after['locale'], $after['version']])->toBe(['booking.doctor_new', 'email', 'en', 2]);
    $all = strtolower(json_encode(array_filter((array) $line, is_scalar(...)), JSON_THROW_ON_ERROR));
    foreach (['xylophone', 'quartz', 'marmalade', 'monday'] as $word) {
        expect($all)->not->toContain($word);
    }
})->with(['message_text.saved', 'message_text.published', 'message_text.restored']);
