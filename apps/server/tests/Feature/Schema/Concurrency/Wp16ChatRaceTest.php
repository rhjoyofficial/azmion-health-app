<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Calls\Actions\Chat\WriteMessage;
use App\Modules\Calls\Models\CallMessage;
use Illuminate\Support\Facades\DB;
use Tests\Support\CallScene;
use Tests\Support\RacePair;

/*
 * The lines of a chat (plan-WP-16 decision 19) with the REAL Action on two connections that commit: a page asks for "what came after the
 * last line I have", so a line may never stand before one that somebody has read already.
 */

beforeEach(function (): void {
    $this->pair = new RacePair;
    $this->scene = CallScene::inARace($this->pair);
});

afterEach(function (): void {
    CallScene::afterTheRace($this->pair);
    $this->pair->down();
});

function chat16_race_write(CallScene $scene, User $user, string $line): string
{
    app()->forgetScopedInstances();

    return app(WriteMessage::class)->handle($user, $scene->consultId, $line)->id;
}

it('puts the line of the slower one behind the line of the faster one', function (string $level): void {
    $scene = $this->scene;
    $answer = $this->pair->raceThenAgain($level,
        fn (): string => chat16_race_write($scene, $scene->patient, 'First'),
        fn (): string => chat16_race_write($scene, $scene->doctorLogin, 'Second'),
    );
    [$lines, $times] = $this->pair->on(fn (): array => [CallMessage::query()->orderBy('sent_at')->get()->map(fn (CallMessage $one): ?string => $one->body_enc)->all(),
        DB::table('call_messages')->distinct()->count('sent_at')]);

    expect($answer['error'])->toBeNull()->and($answer['waited'])->toBeTrue()->and($lines)->toBe(['First', 'Second'])->and($times)->toBe(2);
})->with(RacePair::LEVELS);

it('takes no line any more when the consult is called off in the same moment', function (string $level): void {
    $scene = $this->scene;
    $answer = $this->pair->raceThenAgain($level,
        fn () => DB::table('consults')->where('id', $scene->consultId)->update(['status' => 'cancelled']),
        fn (): string => chat16_race_write($scene, $scene->patient, 'Too late'),
    );

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'chat_closed'])
        ->and($this->pair->on(fn (): int => CallMessage::query()->count()))->toBe(0);
})->with(RacePair::LEVELS);
