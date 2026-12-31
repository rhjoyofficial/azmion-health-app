<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Calls\Actions\Consent\AgreeByVoice;
use App\Modules\Calls\Actions\Consent\ConfirmSpokenConsent;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Enums\EndReason;
use Illuminate\Support\Facades\DB;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\FakeRecorder;
use Tests\Support\RacePair;

/*
 * Race C5 (plan-WP-16 "Lock order"): "Confirmed" against the end of the clock, on two connections that commit, both orders. One end, and
 * never a consent on a consult that was cancelled.
 */

beforeEach(function (): void {
    $this->pair = new RacePair;
    $this->scene = CallScene::inARace($this->pair, child: true);
    $this->pair->committed(function (): void {
        $scene = $this->scene;
        DB::table('consults')->where('id', $scene->consultId)->update(['consent_record_id' => null]);
        FakeRecorder::bind($scene->server);
        $scene->clock->set(CalendarFixtures::at(CallScene::AT));
        $scene->enter($scene->doctorLogin);
        $scene->enter($scene->patient);
        $scene->look();
        $scene->clock->advance('1 second');
        $scene->start();
        // The second look of one second is left out.
        $scene->clock->advance('1 second');
        app()->forgetScopedInstances();
        app(AgreeByVoice::class)->handle($scene->doctorLogin, $scene->consultId);
        // Both voices have to run into a file before a yes can be confirmed.
        $scene->run(30);
    });
});

afterEach(function (): void {
    CallScene::afterTheRace($this->pair);
    $this->pair->down();
});

it('ends once, whoever comes first', function (string $level, bool $confirmsFirst): void {
    $scene = $this->scene;
    $confirm = function () use ($scene): void {
        app()->forgetScopedInstances();
        app(ConfirmSpokenConsent::class)->handle($scene->doctorLogin, $scene->consultId);
    };
    $refuse = function () use ($scene): void {
        app()->forgetScopedInstances();
        app(EndCall::class)->bySystem($scene->consultId, EndReason::ConsentRefused, $scene->session()->id);
    };
    $answer = $confirmsFirst ? $this->pair->raceThenAgain($level, $confirm, $refuse) : $this->pair->raceThenAgain($level, $refuse, $confirm);
    [$status, $consents] = $this->pair->on(fn (): array => [$scene->consultRow()->status, ConsentRecord::query()->where('consult_id', $scene->consultId)->where('method', 'doctor_verbal')->count()]);

    expect($answer['waited'])->toBeTrue()->and([$status, $consents, $answer['error']])->toBe($confirmsFirst ? ['in_progress', 1, null] : ['cancelled', 0, 'no_consent_talk']);
})->with(RacePair::LEVELS)->with(['confirmed first' => [true], 'the clock first' => [false]]);
