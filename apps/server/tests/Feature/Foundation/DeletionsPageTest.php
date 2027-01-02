<?php

declare(strict_types=1);

use App\Core\DataRights\Retention\Models\RetentionRun;
use App\Core\DataRights\Retention\RetentionNight;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Actions\ReleaseRetentionRun;
use App\Modules\Foundation\Jobs\RunReleasedRetentionJob;
use App\Modules\Foundation\Models\DeletionLog;
use App\Modules\Foundation\Models\FraudSignal;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminGrants;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;
use Tests\Support\TextFixtures;

/*
 * AD-58 (plan-WP-25): what the nightly deletion took, what the next night takes, and the one button: a run the brake stopped goes on, with
 * a reason and the second step. The page says nothing about whose row it was.
 */

const W25_PAGE = '/admin/deletions';

const W25_WHY = 'Looked at the list, these are old signals';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
    AccessFixtures::profile($this->admin, 'Admin One');
});

/** @return array<string, mixed> */
function w25e_page(string $query = ''): array
{
    return TextFixtures::page(W25_PAGE.$query, 'admin/deletions/index', 'DeletionsPage', 'pages/admin/deletions/types.ts');
}

/** @return array<string, mixed> */
function w25e_rule(string $key = 'foundation.fraud_signals'): array
{
    return collect(w25e_page()['rules'])->firstOrFail('rule', $key);
}

/** So many old signals about one person, and the two nights that end with the brake. */
function w25e_stopped(int $signals = 11): RetentionRun
{
    $person = Person::factory()->create();
    FraudSignal::factory()->count($signals)->create(['subject_type' => 'person', 'subject_id' => $person->id, 'created_at' => '2024-01-01 10:00+00',
        // One subject has one open line at most.
        'status' => 'dismissed', 'reviewed_at' => '2024-01-02 10:00+00', 'decided_note' => 'A family with one phone', 'quiet_until' => '2024-04-01 10:00+00']);
    foreach (['1 minute', '1 day'] as $wait) {
        test()->clock->advance($wait);
        $run = app(RetentionNight::class)->run('foundation.fraud_signals')[0]->refresh();
    }

    return $run;
}

function w25e_release(RetentionRun $run, string $reason = W25_WHY): mixed
{
    return PeopleFixtures::form('post', W25_PAGE."/runs/{$run->id}/release", ['reason' => $reason], W25_PAGE);
}

it('shows each rule with its time, what the next night takes and how the last one went', function (): void {
    RightsFixtures::panel($this->admin);
    // Only a decided one goes: an open one stays, however old it is.
    FraudSignal::factory()->create(['created_at' => '2024-01-01 10:00+00', 'status' => 'dismissed', 'reviewed_at' => '2024-01-02 10:00+00',
        'decided_note' => 'A family with one phone', 'quiet_until' => '2024-04-01 10:00+00']);
    $rule = w25e_rule();
    expect($rule)->toMatchArray(['keeps' => 2, 'unit' => 'years', 'dueNext' => 1, 'heldNext' => 0, 'last' => null])
        ->and(w25e_page()['nextNight'])->toBe('2027-01-16T02:00:00+06:00');

    $run = w25e_stopped();
    // A day went by, so the session is over.
    RightsFixtures::panel($this->admin);
    expect($run->status)->toBe('stopped')->and(w25e_rule()['last'])->toMatchArray(['id' => $run->id, 'status' => 'stopped', 'reason' => 'brake_percent', 'due' => 12, 'deleted' => 0,
        'releaseUrl' => W25_PAGE."/runs/{$run->id}/release"]);
});

it('lists what was deleted, newest first, by kind, rule and day of Dhaka, and never a person', function (): void {
    RightsFixtures::panel($this->admin);
    $person = Person::factory()->create();
    $line = fn (string $kind, string $rule, string $at): string => (string) DeletionLog::factory()->create(['data_type' => $kind, 'rule_key' => $rule, 'person_id' => $person->id, 'deleted_at' => $at])->id;
    $old = $line('device_sessions', 'retention.device_sessions.days_after_revoke', '2027-01-10 17:59+00');
    $new = $line('users', 'accounts.deletion', '2027-01-10 18:00+00');

    $page = w25e_page();
    expect(array_column($page['rows']['data'], 'id'))->toBe([$new, $old])->and($page['kinds'])->toBe(['device_sessions', 'users'])
        ->and($page['ruleKeys'])->toBe(['accounts.deletion', 'retention.device_sessions.days_after_revoke'])
        ->and(json_encode($page))->not->toContain($person->id)
        ->and(array_column(w25e_page('?filter[kind]=users')['rows']['data'], 'id'))->toBe([$new])
        ->and(array_column(w25e_page('?filter[rule]=accounts.deletion')['rows']['data'], 'id'))->toBe([$new])
        ->and(array_column(w25e_page('?filter[day]=2027-01-10')['rows']['data'], 'id'))->toBe([$old])
        ->and(array_column(w25e_page('?filter[day]=2027-01-11')['rows']['data'], 'id'))->toBe([$new]);
    foreach (['day' => '10-01-2027', 'run' => 'x', 'person' => $person->id] as $filter => $value) {
        $this->getJson(W25_PAGE."?filter[{$filter}]={$value}")->assertStatus(422);
    }
});

it('lets a stopped run go on: exactly what it had counted, never what is under a hold by now, and once only', function (): void {
    $run = w25e_stopped();
    $held = Person::factory()->create();
    DB::table('fraud_signals')->orderBy('id')->limit(1)->update(['subject_id' => $held->id]);
    LegalHold::factory()->create(['person_id' => $held->id]);
    RightsFixtures::panel($this->admin, stepUp: true);

    w25e_release($run)->assertRedirect(W25_PAGE)->assertSessionHasNoErrors();

    $audit = AccessFixtures::audits('retention_run.released');
    expect($run->refresh()->only(['status', 'due', 'deleted', 'released_by', 'release_reason']))->toBe(['status' => 'done', 'due' => 11, 'deleted' => 10, 'released_by' => $this->admin->id, 'release_reason' => W25_WHY])
        ->and(FraudSignal::query()->pluck('subject_id')->all())->toBe([$held->id])
        ->and($audit)->toHaveCount(1)->and($audit[0]->reason)->toBe(W25_WHY)->and($audit[0]->subject_id)->toBe($run->id)
        ->and(w25e_rule()['last'])->toMatchArray(['releasedByName' => 'Admin One', 'releaseReason' => W25_WHY, 'releaseUrl' => null]);

    w25e_release($run)->assertSessionHasErrors('form');
    expect(AccessFixtures::audits('retention_run.released'))->toHaveCount(1);
});

it('lets somebody who may only look see the page without the button, and never release: 403, no job, nothing deleted', function (): void {
    Bus::fake([RunReleasedRetentionJob::class]);
    $run = w25e_stopped();
    $reader = AccessFixtures::actor(['OPS']);
    AdminGrants::unguarded(fn () => DB::statement("INSERT INTO role_permissions (role_id, permission_id)
        SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'OPS' AND p.key = 'foundation.backups.read_status'"));
    app(PermissionSet::class)->flush();
    RightsFixtures::panel($reader, stepUp: true);

    expect($reader->can('foundation.backups.read_status'))->toBeTrue()->and($reader->can('foundation.retention.release'))->toBeFalse()
        ->and(w25e_rule()['last'])->toMatchArray(['id' => $run->id, 'status' => 'stopped', 'releaseUrl' => null]);
    $this->postJson(W25_PAGE."/runs/{$run->id}/release", ['reason' => W25_WHY])->assertForbidden();
    // The door inside asks again, whoever calls it.
    expect(fn () => app(ReleaseRetentionRun::class)->handle($reader, $run->id, W25_WHY))->toThrow(AuthorizationException::class)
        ->and($run->refresh()->released_at)->toBeNull()->and(FraudSignal::query()->count())->toBe(11);
    Bus::assertNotDispatched(RunReleasedRetentionJob::class);
});

it('asks for a fresh second step inside too, not only at the route', function (): void {
    Bus::fake([RunReleasedRetentionJob::class]);
    $run = w25e_stopped();
    RightsFixtures::panel($this->admin);

    expect(AccessFixtures::problem(fn () => app(ReleaseRetentionRun::class)->handle($this->admin, $run->id, W25_WHY)))->toBe('step_up_required')
        ->and($run->refresh()->released_at)->toBeNull();
    Bus::assertNotDispatched(RunReleasedRetentionJob::class);
});

it('deletes nothing when the time was changed after the count', function (): void {
    $run = w25e_stopped();
    MessageFixtures::setting('retention.fraud_signals.years', 3);
    RightsFixtures::panel($this->admin, stepUp: true);
    w25e_release($run)->assertRedirect(W25_PAGE);

    expect($run->refresh()->only(['status', 'reason', 'deleted']))->toBe(['status' => 'failed', 'reason' => 'new_value', 'deleted' => 0])->and(FraudSignal::query()->count())->toBe(11);
});

it('asks for the second step, a real reason, the right, and a run that is stopped', function (): void {
    Bus::fake([RunReleasedRetentionJob::class]);
    $run = w25e_stopped();
    RightsFixtures::panel($this->admin);
    w25e_release($run)->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');

    RightsFixtures::panel($this->admin, stepUp: true);
    w25e_release($run, ' too short ')->assertSessionHasErrors('reason');
    $this->postJson(W25_PAGE.'/runs/'.Str::uuid7().'/release', ['reason' => W25_WHY])->assertNotFound();
    $done = RetentionRun::query()->where('status', 'counted')->firstOrFail();
    $this->postJson(W25_PAGE."/runs/{$done->id}/release", ['reason' => W25_WHY])->assertStatus(409);

    RightsFixtures::panel(AccessFixtures::actor(['OPS']), stepUp: true);
    $this->getJson(W25_PAGE)->assertForbidden();
    $this->postJson(W25_PAGE."/runs/{$run->id}/release", ['reason' => W25_WHY])->assertForbidden();

    expect($run->refresh()->released_at)->toBeNull();
    Bus::assertNotDispatched(RunReleasedRetentionJob::class);
});
