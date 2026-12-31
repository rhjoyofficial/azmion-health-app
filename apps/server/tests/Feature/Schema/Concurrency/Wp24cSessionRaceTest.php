<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Booking\Actions\Assist\EndAssistSession;
use App\Modules\Booking\Actions\Assist\OpenAssistSession;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Foundation\Models\OtpCode;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\HelperFixtures as Help;
use Tests\Support\PeopleFixtures;
use Tests\Support\RacePair;

/*
 * Two health workers at once (plan-WP-24 decision 22): each has a code of their own for one patient. Two connections that commit, at both
 * levels. In the end one session is open, and the database holds that.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->marker = (string) Str::uuid7();
    usleep(2_000);
    $this->pair = new RacePair;
    [$this->first, $this->second, $this->person, $this->codes] = $this->pair->committed(function (): array {
        (new SettingDefinitionSeeder)->run();
        (new PermissionCatalogueSeeder)->run();
        (new NotificationTemplateSeeder)->run();
        [$first, $second] = [Help::worker(), Help::worker()];
        [$user, $person] = PeopleFixtures::patient('Rahima Begum');
        $code = fn (string $worker): string => OtpCode::factory()->create(['purpose' => 'assist_session', 'audience' => 'staff', 'asked_by_user_id' => $worker,
            'phone_hash' => $user->phone_hash, 'consumed_at' => CarbonImmutable::now()])->id;

        return [$first, $second, $person, [$first->id => $code($first->id), $second->id => $code($second->id)]];
    });
    $this->open = fn ($worker) => function () use ($worker): string {
        app()->forgetScopedInstances();
        auth()->setUser($worker);

        return app(OpenAssistSession::class)->handle($worker, $this->codes[$worker->id], $this->person->id)->id;
    };
    $this->left = fn (): array => $this->pair->on(fn (): array => AssistSession::query()->where('person_id', $this->person->id)
        ->orderBy('created_at')->orderBy('id')->get()->map(fn (AssistSession $one): array => [$one->health_worker_user_id, $one->status, $one->closed_by])->all());
});

afterEach(function (): void {
    $this->pair->on(function (): void {
        DB::statement('SET session_replication_role = replica');
        DB::delete('DELETE FROM role_permissions WHERE role_id >= ?::uuid OR permission_id >= ?::uuid', [$this->marker, $this->marker]);
        DB::delete('DELETE FROM user_two_factor WHERE user_id >= ?::uuid', [$this->marker]);
    });
    $this->pair->down();
});

it('leaves one open session of two workers who open at the same moment', function (string $level): void {
    $second = $this->pair->raceThenAgain($level, ($this->open)($this->first), ($this->open)($this->second));

    $left = ($this->left)();
    expect([$second['waited'], $second['error']])->toBe([true, null])
        ->and($left)->toHaveCount(2)->and($left)->toContain([$this->first->id, 'closed', 'newer'])->toContain([$this->second->id, 'open', null]);
})->with(RacePair::LEVELS);

it('makes one session of two clicks with one code', function (string $level): void {
    $second = $this->pair->raceThenAgain($level, ($this->open)($this->first), ($this->open)($this->first));

    expect([$second['waited'], $second['error']])->toBe([true, null])->and(($this->left)())->toBe([[$this->first->id, 'open', null]]);
})->with(RacePair::LEVELS);

it('has one end when the worker and the hour end it together', function (string $level): void {
    $id = $this->pair->committed(($this->open)($this->first));
    $byWorker = function () use ($id): string {
        app()->forgetScopedInstances();
        app(EndAssistSession::class)->byWorker($this->first, $id);

        return 'done';
    };
    $byHour = function (): string {
        app()->forgetScopedInstances();
        TestClock::install('2027-01-16 06:00:00');
        app(EndAssistSession::class)->overdue();

        return 'done';
    };
    $second = $this->pair->raceThenAgain($level, $byWorker, $byHour);

    expect($second['error'])->toBeNull()->and(($this->left)())->toBe([[$this->first->id, 'closed', 'worker']]);
})->with(RacePair::LEVELS);
