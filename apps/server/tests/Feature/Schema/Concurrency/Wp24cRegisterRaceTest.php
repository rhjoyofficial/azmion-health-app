<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Actions\Assist\RegisterAndHelp;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Foundation\Models\OtpCode;
use Carbon\CarbonImmutable;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\HelperFixtures as Help;
use Tests\Support\RacePair;

/*
 * One number that two health workers register at the same moment, and one that a worker registers with two clicks (plan-WP-24 decision 27). Two
 * connections that commit, at both levels. In the end the number has one login with one person.
 */

const REGISTER_RACE_PHONE = '+8801711246810';

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->marker = (string) Str::uuid7();
    usleep(2_000);
    $this->pair = new RacePair;
    [$this->first, $this->second, $this->codes, $this->versions] = $this->pair->committed(function (): array {
        (new SettingDefinitionSeeder)->run();
        (new PermissionCatalogueSeeder)->run();
        (new NotificationTemplateSeeder)->run();
        (new ConsentDocumentSeeder)->run();
        [$first, $second] = [Help::worker(), Help::worker()];
        $code = fn (string $worker): string => OtpCode::factory()->create(['purpose' => 'sign_up', 'audience' => 'staff', 'asked_by_user_id' => $worker,
            'phone_hash' => BlindIndex::of(BlindIndex::PHONE, REGISTER_RACE_PHONE), 'consumed_at' => CarbonImmutable::now()])->id;

        return [$first, $second, [$first->id => $code($first->id), $second->id => $code($second->id)], AccountsFlowsFixtures::versions()];
    });
    $this->register = fn ($worker) => function () use ($worker): ?string {
        app()->forgetScopedInstances();
        auth()->setUser($worker);

        return app(RegisterAndHelp::class)->handle($worker, $this->codes[$worker->id], REGISTER_RACE_PHONE,
            ['display_name' => 'Rahima Begum', 'birth_date' => '1990-04-12', 'sex' => 'female', 'upazila_id' => null, 'preferred_language' => 'bn'],
            ['ticks' => ['signup_required' => true, 'signup_optional' => false], 'versions' => $this->versions, 'shown' => 'bn'])?->id;
    };
    /** Logins of the number, their people, the sessions with them. */
    $this->left = fn (): array => $this->pair->on(function (): array {
        $logins = User::query()->where('account_kind', 'patient')->where('id', '>=', $this->marker)->pluck('id');
        $people = DB::table('persons')->whereIn('user_id', $logins)->pluck('id');

        return [$logins->count(), $people->count(), AssistSession::query()->whereIn('person_id', $people)->pluck('health_worker_user_id')->all()];
    });
});

afterEach(function (): void {
    $this->pair->on(function (): void {
        DB::statement('SET session_replication_role = replica');
        DB::delete('DELETE FROM role_permissions WHERE role_id >= ?::uuid OR permission_id >= ?::uuid', [$this->marker, $this->marker]);
        DB::delete('DELETE FROM user_two_factor WHERE user_id >= ?::uuid', [$this->marker]);
    });
    $this->pair->down();
});

it('makes one login of two clicks with one code', function (string $level): void {
    $second = $this->pair->raceThenAgain($level, ($this->register)($this->first), ($this->register)($this->first));

    expect([$second['waited'], $second['error']])->toBe([true, null])->and($second['value'])->not->toBeNull()->and(($this->left)())->toBe([1, 1, [$this->first->id]]);
})->with(RacePair::LEVELS);

it('makes one login of two workers, each with a right code', function (string $level): void {
    $second = $this->pair->raceThenAgain($level, ($this->register)($this->first), ($this->register)($this->second));

    // The slower one hears that the number is taken. Asked once more they learn that it has an account, whose holder must say who the person is.
    expect($second['waited'])->toBeTrue()->and($second['error'] === 'number_taken' || ($second['error'] === null && $second['value'] === null))->toBeTrue()
        ->and(($this->left)())->toBe([1, 1, [$this->first->id]]);
})->with(RacePair::LEVELS);
