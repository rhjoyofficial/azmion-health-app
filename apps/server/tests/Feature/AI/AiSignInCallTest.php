<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Http\Support\CallState;
use App\Modules\Calls\Support\RecordingShown;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AiServiceFake;
use Tests\Support\CallScene;
use Tests\Support\ContentFixtures;
use Tests\Support\FakeRecorder;
use Tests\Support\MessageFixtures;

uses(RefreshDatabase::class);

/*
 * The sign "AI is listening" (FR-CALL-12, plan-WP-16 R1): only when the office has switched it on, and then only while it is true. The
 * words "this call is recorded" are another thing and always there.
 */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    FakeRecorder::bind($this->scene->server);
    AiServiceFake::boot();
    /** What each side of the call is told. @return list<bool> the patient, the doctor */
    $this->signs = function (): array {
        $consult = $this->scene->consultRow();
        $sign = function (string $userId, CallRole $role) use ($consult): bool {
            app()->forgetScopedInstances();

            return app(CallState::class)->of($consult, $userId, $role)['aiListens'];
        };

        return [$sign($this->scene->patient->id, CallRole::Patient), $sign($this->scene->doctorLogin->id, CallRole::Doctor)];
    };
});
afterEach(fn () => ContentFixtures::removeObjects());

it('is off as long as nobody has switched it on, also while the AI hears the call', function (): void {
    $this->scene->talking(30);

    expect(app(RecordingShown::class)->of($this->scene->consultRow(), $this->scene->session()))->toBe('runs')->and(($this->signs)())->toBe([false, false]);
});

it('stands on both pages while the call is recorded for the AI, and not before', function (): void {
    AiServiceFake::setting('ai.indicator', true);
    expect(($this->signs)())->toBe([false, false]);

    $this->scene->talking(30);
    expect(($this->signs)())->toBe([true, true]);
});

it('never says it when the AI hears nothing', function (Closure $why): void {
    AiServiceFake::setting('ai.indicator', true);
    $this->scene->talking(30);
    $why();

    expect(($this->signs)())->toBe([false, false]);
})->with([
    'the office has switched the drafts off' => [fn () => AiServiceFake::setting('doctor.drafts', false)],
    'the patient does not want the AI' => [function (): void {
        app()->forgetScopedInstances();
        app(SetAiListening::class)->handle(test()->scene->patient, test()->scene->person->id, false);
    }],
    'real patients, and there is only the practice AI' => [fn () => MessageFixtures::setting('system.sample_mode', false)],
]);
