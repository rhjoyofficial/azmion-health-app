<?php

declare(strict_types=1);

use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Support\Assist;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\HelperFixtures as Help;

/*
 * Assist::proven() is the only way to the value that says "a health worker helps here" (plan-WP-24 decision 24). It believes the
 * database, never the model in its hands, and hold() asks again inside the transaction that writes.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    [, $this->person] = BookingFixtures::signedUp();
    $this->worker = Help::worker();
    $this->session = Help::session($this->worker, $this->person);
});

it('says who helps whom, and in which session', function (): void {
    $assist = Assist::proven($this->session);

    expect([$assist->sessionId, $assist->healthWorkerUserId, $assist->personId])->toBe([$this->session->id, $this->worker->id, $this->person->id]);
});

it('is made nowhere else', function (): void {
    expect((new ReflectionClass(Assist::class))->getConstructor()?->isPrivate())->toBeTrue();
});

it('does not believe a session that is only in memory', function (): void {
    [, $other] = BookingFixtures::signedUp();
    $made = AssistSession::factory()->make(['health_worker_user_id' => $this->worker->id, 'person_id' => $other->id]);
    expect(fn () => Assist::proven($made))->toThrow(NotFoundHttpException::class);

    // A row that is there, with another patient written over it in memory.
    $this->session->person_id = $other->id;
    expect(Assist::proven($this->session)->personId)->toBe($this->person->id);
});

it('is no more once the session is over', function (Closure $end): void {
    $end->call($this);

    expect(fn () => Assist::proven($this->session))->toThrow(NotFoundHttpException::class);
})->with([
    'ended by the patient' => [fn () => DB::update("UPDATE assist_sessions SET status = 'closed', closed_at = now(), closed_by = 'patient'")],
    'past its hour' => [fn () => $this->clock->advance('4 hours')],
    'a worker who is locked' => [fn () => DB::update("UPDATE users SET status = 'locked' WHERE id = ?", [$this->worker->id])],
]);

it('is not proven by the newer session of the same two', function (): void {
    $this->session->update(['status' => 'closed', 'closed_at' => CarbonImmutable::now(), 'closed_by' => 'newer']);
    Help::session($this->worker, $this->person);

    expect(fn () => Assist::proven($this->session))->toThrow(NotFoundHttpException::class);
});

describe('hold()', function (): void {
    it('asks again under the lock of the session', function (): void {
        $assist = Assist::proven($this->session);
        DB::transaction(fn () => $assist->hold());

        $this->session->update(['status' => 'closed', 'closed_at' => CarbonImmutable::now(), 'closed_by' => 'patient']);

        expect(fn () => DB::transaction(fn () => $assist->hold()))->toThrow(NotFoundHttpException::class);
    });

    it('asks the hour and the login too, not only the row', function (): void {
        $assist = Assist::proven($this->session);
        DB::update("UPDATE users SET status = 'locked' WHERE id = ?", [$this->worker->id]);
        app(PersonAccess::class)->forget();

        expect(fn () => DB::transaction(fn () => $assist->hold()))->toThrow(NotFoundHttpException::class);
    });
});
