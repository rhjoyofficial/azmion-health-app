<?php

declare(strict_types=1);

use App\Modules\AI\Events\HelperTalkMoved;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\HelperScene;

uses(RefreshDatabase::class);

/* What is written to the helper is health data: sealed in its table, and in no log, trail, event or notice (plan-WP-21, Security). */

it('keeps the words sealed and says them nowhere else', function (): void {
    $scene = HelperScene::signedUp();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$logged): void {
        $logged[] = json_encode([$line->message, $line->context], JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
    $scene->ai->results['triage'] = ['level' => 'nonsense'];
    $scene->say(HelperScene::ASKED);
    $scene->work();
    $scene->say(HelperScene::DANGER);
    $everything = implode("\n", [
        ...$logged,
        ...DB::table('ai_chat_messages')->pluck('body_enc'),
        ...array_map(static fn (object $row): string => (string) json_encode($row), [...DB::table('audit_logs')->get(), ...DB::table('access_logs')->get(), ...DB::table('notifications')->get(), ...DB::table('ai_jobs')->get(['kind', 'status', 'error', 'subject_id'])]),
    ]);

    expect($logged)->not->toBe([])->and($everything)->not->toContain('throat')->not->toContain('chest pain')->and(json_encode((new HelperTalkMoved('x'))->broadcastWith()))->toBe('[]')
        ->and((new HelperTalkMoved('x'))->broadcastOn()->name)->toBe('private-ai-chat-sessions.x');
});
