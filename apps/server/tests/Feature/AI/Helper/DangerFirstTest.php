<?php

declare(strict_types=1);

use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\Booking\Actions\Danger\CheckDangerSigns;
use App\Modules\Booking\Models\DangerSignCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AiServiceFake;
use Tests\Support\HelperPagesContract;
use Tests\Support\HelperScene;

uses(RefreshDatabase::class);

/*
 * The words of a danger come before everything that can say no (plan-WP-21 decisions 1 to 6), each step tried with the ones behind it broken.
 * Whoever writes them sees 999, whatever else is wrong.
 */

beforeEach(function (): void {
    $this->scene = HelperScene::signedUp();
});

/** What a warning always is. @param array<string, mixed> $sent */
function danger21_isWarned(array $sent): void
{
    expect(HelperPagesContract::mismatches('HelperSent', $sent))->toBe([])->and($sent['isDanger'])->toBeTrue()
        ->and($sent['talk']['level'])->toBe('danger')->and($sent['talk']['help']['number'])->toBe('999')->and($sent['talk']['isWaiting'])->toBeFalse();
}

it('answers with 999 at once, asks no AI, and keeps a danger check for the person', function (): void {
    $sent = $this->scene->say(HelperScene::DANGER)->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->json();
    danger21_isWarned($sent);
    $check = DangerSignCheck::query()->sole();
    $talk = AiChatSession::query()->sole();

    expect($sent['isKept'])->toBeTrue()->and($this->scene->kinds())->toBe(['question', 'danger'])
        ->and($sent['talk']['lines'][1]['text'])->toContain('999')
        ->and([$check->person_id, $check->checked_by_user_id, $check->context, $check->outcome, $check->continued_to])->toBe([$this->scene->person->id, $this->scene->user->id, 'ai_chat', 'emergency_shown', null])
        ->and(DB::table('danger_signs')->whereIn('id', $check->ticked_sign_ids)->pluck('code')->all())->toBe(['chest_pain'])
        ->and($talk->highest_triage)->toBe('danger')
        ->and(AiChatMessage::query()->pluck('danger_check_id')->unique()->all())->toBe([$check->id])
        ->and(HelperScene::jobs())->toBe([])->and($this->scene->ai->calls)->toBe([]);
});

it('warns whatever is broken behind the words', function (Closure $breaks): void {
    $this->scene->open();
    $breaks($this->scene);

    danger21_isWarned($this->scene->say(HelperScene::DANGER)->assertCreated()->json());
    expect($this->scene->job())->toBeNull();
})->with([
    'the limit is reached' => [function (HelperScene $scene): void {
        AiServiceFake::setting('rate_limits.ai_helper', ['hour' => 1, 'day' => 1]);
        $scene->say('Hello');
        $scene->say('Hello again')->assertStatus(429);
    }],
    'the AI service is away' => [fn (HelperScene $scene) => $scene->ai->silent = ['GET', 'POST', 'PUT', 'DELETE']],
    'no AI is set up' => [fn () => DB::table('ai_vendors')->delete()],
    'every switch is off' => [fn () => HelperScene::sortsNothing()],
    'no topic is published' => [fn () => DB::table('rule_sets')->where('kind', 'helper_topics')->update(['status' => 'retired'])],
    'the talk was closed' => [fn (HelperScene $scene) => $scene->call('POST', "talks/{$scene->talkId}/end")->assertNoContent()],
]);

it('reads a text that is too long, and the words of a danger split over three lines', function (): void {
    danger21_isWarned($this->scene->say(str_repeat('It began in the morning. ', 60).HelperScene::DANGER)->assertCreated()->json());

    $this->scene->talkId = '';
    $this->scene->call('POST', 'talks/'.AiChatSession::query()->sole()->id.'/end');
    $this->scene->say('He sits there and holds his chest')->assertCreated();
    expect($this->scene->say('pain, he says')->assertCreated()->json('isDanger'))->toBeTrue();
});

it('warns without a key, and with rubbish beside the text', function (): void {
    $this->scene->open();
    $sent = $this->scene->call('POST', "talks/{$this->scene->talkId}/messages", ['text' => HelperScene::DANGER, 'clientKey' => ['x'], 'topic' => ['y']])->assertCreated()->json();
    danger21_isWarned($sent);
});

it('knows every published phrase in both languages', function (string $phrase): void {
    expect($this->scene->say("Hello, {$phrase} !!")->assertCreated()->json('isDanger'))->toBeTrue();
})->with(['chest pain', 'CHEST PAINS', "can't breathe", 'short of breath', 'বুকে ব্যথা', 'বাবা শ্বাস নিতে পারছেন না']);

it('warns also when nothing can be stored', function (): void {
    $this->scene->open();
    DB::unprepared("CREATE FUNCTION pg_temp.broken() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''disk full''; END'; CREATE TRIGGER broken BEFORE INSERT ON ai_chat_messages FOR EACH ROW EXECUTE FUNCTION pg_temp.broken()");
    $sent = $this->scene->say(HelperScene::DANGER)->assertCreated()->json();

    expect([$sent['isDanger'], $sent['isKept']])->toBe([true, false])->and(HelperPagesContract::mismatches('HelperSent', $sent))->toBe([]);
    $this->scene->say(HelperScene::ASKED)->assertStatus(500);
});

it('warns when the check cannot be kept, and keeps the line', function (): void {
    $this->scene->open();
    DB::unprepared("CREATE FUNCTION pg_temp.broken() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''disk full''; END'; CREATE TRIGGER broken BEFORE INSERT ON danger_sign_checks FOR EACH ROW EXECUTE FUNCTION pg_temp.broken()");
    danger21_isWarned($this->scene->say(HelperScene::DANGER)->assertCreated()->json());
    expect(AiChatMessage::query()->whereNull('danger_check_id')->count())->toBe(2);
});

it('gives no text of the helper any more after a danger, not even to a pressed topic', function (): void {
    $this->scene->say(HelperScene::DANGER);
    $this->scene->say(HelperScene::ASKED)->assertCreated();
    $this->scene->call('POST', "talks/{$this->scene->talkId}/messages", ['topic' => 'dry_throat', 'clientKey' => (string) Str::uuid7()])->assertCreated();

    expect($this->scene->kinds())->toBe(['question', 'danger', 'question', 'danger', 'question', 'danger'])->and(HelperScene::jobs())->toBe([])
        ->and(DangerSignCheck::query()->count())->toBe(1);
});

it('throws away the answer that was on its way when the danger came', function (): void {
    $this->scene->say(HelperScene::ASKED);
    $this->scene->ai->running = 1;
    $this->scene->step();
    $this->scene->say(HelperScene::DANGER);

    expect(HelperScene::jobs())->toBe([['triage', 'switched_off', 'talk_is_over']])->and($this->scene->kinds())->toBe(['question', 'question', 'danger']);
});

it('hears a danger from the AI too, and says the same', function (): void {
    $this->scene->ai->results['triage'] = ['level' => 'danger'];
    $this->scene->say('He is so strange since this morning')->assertCreated();
    $this->scene->work();
    $check = DangerSignCheck::query()->sole();

    expect($this->scene->kinds())->toBe(['question', 'danger'])->and([$check->context, $check->ticked_sign_ids])->toBe(['ai_chat', []])
        ->and(AiChatSession::query()->sole()->highest_triage)->toBe('danger')->and(array_column(HelperScene::jobs(), 0))->toBe(['triage']);
});

it('is closed while no list of danger signs is published, and still names 999', function (): void {
    $this->scene->open();
    DB::table('rule_sets')->where('kind', 'danger_signs')->update(['status' => 'retired']);
    $said = $this->scene->say(HelperScene::ASKED)->assertStatus(503)->json();

    expect([$said['code'], $said['emergencyNumber']])->toBe(['helper_closed', '999'])->and(HelperScene::stored())->toBe(0);
});

it('writes down "this is not what I meant", begins a new talk and checks it just the same', function (): void {
    $this->scene->say(HelperScene::DANGER);
    $first = $this->scene->talkId;
    $this->scene->call('POST', "talks/{$first}/end", ['isNotMeant' => true])->assertNoContent();

    expect(DangerSignCheck::query()->sole()->continued_to)->toBe('left')->and($this->scene->open())->not->toBe($first);
    danger21_isWarned($this->scene->say(HelperScene::DANGER)->json());
    expect(DangerSignCheck::query()->count())->toBe(2);
});

it('leaves "none of these" an own answer after a danger the AI saw', function (): void {
    $this->scene->ai->results['triage'] = ['level' => 'danger'];
    $this->scene->say('He is so strange since this morning');
    $this->scene->work();
    $version = (string) DB::table('rule_sets')->where('kind', 'danger_signs')->where('status', 'active')->value('id');
    app()->forgetScopedInstances();
    $verdict = app(CheckDangerSigns::class)->handle($this->scene->user, $this->scene->person->id, $version, []);

    expect($verdict->isEmergency)->toBeFalse()->and(DangerSignCheck::query()->pluck('outcome')->sort()->values()->all())->toBe(['clear', 'emergency_shown']);
});
