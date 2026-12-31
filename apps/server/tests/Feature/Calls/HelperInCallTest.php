<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Calls\Actions\Chat\WriteMessage;
use App\Modules\Calls\Actions\Invite\InviteToCall;
use App\Modules\Calls\Actions\Room\AskToken;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Support\BesideTheCall;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\MayEnter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\BesideFixtures;
use Tests\Support\CallScene;
use Tests\Support\HelperFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\SettingsFixtures;

uses(RefreshDatabase::class);

/*
 * The health worker joins the call with the patient beside them (plan-WP-24 decision 27, AD-66, FL-37 step 4): as `health_worker`, by the open
 * session alone, into a consult that was booked with help. No chat, no papers, no guests: those are the patient's.
 */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->worker = HelperFixtures::worker();
    DB::table('bookings')->where('id', $this->scene->bookingId)->update(['assisted_by_user_id' => $this->worker->id]);
    DB::table('consults')->where('id', $this->scene->consultId)->update(['assisted_by_user_id' => $this->worker->id]);
    $this->session = BesideFixtures::session($this->worker, $this->scene->patient, $this->scene->person);
    $this->ask = function (?User $user = null, ?CallScene $scene = null): string {
        app()->forgetScopedInstances();
        try {
            app(AskToken::class)->handle($user ?? $this->worker, ($scene ?? $this->scene)->consultId);

            return 'let in';
        } catch (CallProblem $e) {
            return $e->problem;
        } catch (NotFoundHttpException) {
            return '404';
        }
    };
    $this->over = function (): void {
        AssistSession::query()->whereKey($this->session->id)->update(['status' => 'closed', 'closed_by' => 'patient', 'closed_at' => now()]);
        app()->forgetScopedInstances();
    };
});

it('lets the worker in as a health worker, named in the room', function (): void {
    expect(($this->ask)())->toBe('let in')->and($this->scene->place($this->worker)->role)->toBe('health_worker');
});

it('counts as the side of the patient, who may have no phone of their own', function (): void {
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->enter($this->worker);
    $this->scene->start();

    expect($this->scene->session()->refresh()->gate_opened_at)->not->toBeNull();
});

it('keeps the worker out without a session, of a consult without help, and of one that is their own as the doctor', function (): void {
    expect(($this->ask)(HelperFixtures::worker()))->toBe('404');
    DB::table('consults')->where('id', $this->scene->consultId)->update(['assisted_by_user_id' => null]);
    expect(($this->ask)())->toBe('404');
    DB::table('consults')->where('id', $this->scene->consultId)->update(['assisted_by_user_id' => $this->worker->id]);
    PayFixtures::samePhone($this->scene->doctorLogin, $this->worker);
    expect(($this->ask)())->toBe('404');
});

it('puts the worker out of the room at the next look when the session ends', function (): void {
    $this->scene->talking();
    $this->scene->enter($this->worker);
    ($this->over)();
    $this->scene->look();

    expect($this->scene->place($this->worker)->removed_at)->not->toBeNull()->and(($this->ask)())->toBe('404');
});

it('shuts the channel of the call with the session', function (): void {
    $role = function (): ?CallRole {
        app()->forgetScopedInstances();

        return app(MayEnter::class)->role($this->worker->fresh() ?? $this->worker, $this->scene->consultRow());
    };
    expect($role())->toBe(CallRole::HealthWorker);
    ($this->over)();

    expect($role())->toBeNull();
});

it('waits for the voice of the patient when no code was read out', function (): void {
    $scene = CallScene::booked(agreed: false);
    $worker = HelperFixtures::worker();
    DB::table('bookings')->where('id', $scene->bookingId)->update(['assisted_by_user_id' => $worker->id]);
    DB::table('consults')->where('id', $scene->consultId)->update(['assisted_by_user_id' => $worker->id]);
    BesideFixtures::session($worker, $scene->patient, $scene->person);

    expect(($this->ask)($worker, $scene))->toBe('let in');
    expect(fn () => app(GiveBookingConsent::class)->handle($worker, $scene->person->id, $scene->bookingId, 1, 'en'))->toThrow(NotFoundHttpException::class);
});

it('opens the page of the call with nothing of the patient but the call', function (): void {
    test()->flushSession();
    AccessFixtures::signIn($this->worker, stepUp: false);
    $at = "/hw/sessions/{$this->session->id}/consults/{$this->scene->consultId}/call";
    app()->forgetScopedInstances();
    $props = $this->withHeaders(SettingsFixtures::inertia())->get($at)->assertOk()->json('props');

    expect($props['role'])->toBe('health_worker')->and($props['urls']['token'])->toBe("{$at}/token")
        ->and($props['urls']['back'])->toBe("/hw/sessions/{$this->session->id}/bookings/{$this->scene->bookingId}")
        ->and(array_filter(array_intersect_key($props['urls'], array_flip(['messages', 'papers', 'invitations', 'ringAnswer', 'ringDecline', 'takeConsentBack', 'start', 'end', 'spokenConsent']))))->toBe([]);
    $this->postJson("{$at}/token")->assertOk()->assertJsonStructure(['token', 'place']);
    $this->getJson("{$at}/state")->assertOk();
    ($this->over)();
    $this->postJson("{$at}/token")->assertNotFound();
    $this->getJson("{$at}/state")->assertNotFound();
});

it('has no way into chat, papers and invitations, also behind the Actions', function (): void {
    $this->scene->talking();
    $this->scene->enter($this->worker);
    app()->forgetScopedInstances();

    $consult = $this->scene->consultRow();
    expect(fn () => app(WriteMessage::class)->handle($this->worker, $consult->id, 'hello'))->toThrow(CallProblem::class)
        ->and(app(BesideTheCall::class)->mayRead($consult, CallRole::HealthWorker))->toBeFalse()
        ->and(fn () => app(InviteToCall::class)->handle($this->worker, $consult->id, '+8801911000001'))->toThrow(NotFoundHttpException::class);
});
