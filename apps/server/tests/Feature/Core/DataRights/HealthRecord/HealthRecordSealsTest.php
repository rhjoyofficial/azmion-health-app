<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Core\Database\Partitions;
use App\Core\DataRights\HealthRecord\HealthRecordRule;
use App\Core\DataRights\HealthRecord\HealthRecordYears;
use App\Core\DataRights\Retention\RetentionNight;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\SealCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\HealthRecordFixtures;
use Tests\Support\PharmacyFixtures;

/*
 * The nightly look at the seals and the papers that ended with their health record (plan-WP-25 decision 7). Whoever can delete a signed paper
 * by force can write into the log of deletions too, so its line alone excuses nothing: the list outside must be old enough for it.
 */

beforeEach(function (): void {
    Storage::fake('local');
    $this->clock = HealthRecordFixtures::boot();
    $this->record = HealthRecordFixtures::whole();
    $this->paper = HealthRecordFixtures::signedPaper($this->record['person']);
    $this->version = (string) $this->paper->current_version_id;
    // The list of tonight, outside of the database.
    expect(w25s_look()['problems'])->not->toContain($this->version);
});

/** @return array{problems: string, ended: int} */
function w25s_look(): array
{
    app()->forgetScopedInstances();
    $result = app(SealCheck::class)->run();

    return ['problems' => implode("\n", $result['problems']), 'ended' => $result['ended']];
}

/** So many days go by, for the rows as well. */
function w25s_later(string $days): void
{
    HealthRecordFixtures::older('9 years');
    test()->clock->advance($days);
    app(Partitions::class)->ensureAll();
}

function w25s_byForce(callable $change): void
{
    HealthRecordFixtures::pastGuards($change);
}

/** A run as a clever forger would write it, too. */
function w25s_run(string $rule = HealthRecordRule::KEY, string $status = 'done'): string
{
    $now = test()->clock->now()->format('Y-m-d H:i:s.uP');
    $deleted = $status === 'done' ? 1 : 0;
    DB::table('retention_runs')->insert(['id' => $id = strtolower((string) Str::uuid7()), 'rule' => $rule, 'setting' => HealthRecordYears::RULE, 'rule_value' => '5', 'status' => $status,
        'started_at' => $now, 'seen_at' => $now, 'finished_at' => $now, 'due' => $deleted, 'deleted' => $deleted]);

    return $id;
}

/** @param  array<string, mixed>  $other */
function w25s_line(string $version, string $run, array $other = []): void
{
    DB::table('deletion_logs')->insert([...['data_type' => 'prescription_versions', 'record_id' => $version, 'person_id' => test()->record['person']->id, 'method' => 'deleted', 'trigger' => 'retention',
        'rule_key' => HealthRecordYears::RULE, 'rule_value' => '5', 'job_run_id' => $run, 'files_deleted' => 0, 'deleted_at' => test()->clock->now()->format('Y-m-d H:i:s.uP')], ...$other]);
}

it('is silent about a paper that went with its record, and about one that stays emptied for an order, and counts them', function (): void {
    $other = HealthRecordFixtures::whole('Karim Ali');
    $order = PharmacyFixtures::sent($other['user'], $ordered = HealthRecordFixtures::signedPaper($other['person']), PharmacyFixtures::pharmacy($other['person']),
        ['itemIds' => [PharmacyFixtures::items((string) $ordered->current_version_id)[0]]]);
    w25s_byForce(fn () => DB::table('service_orders')->where('id', $order->id)->update(['status' => 'cancelled']));
    app(AuditLogger::class)->audit('prescription.cancelled', PrescriptionVersion::query()->findOrFail($this->version));
    $this->clock->advance('24 hours');
    w25s_look();
    w25s_later('1900 days');
    expect(HealthRecordFixtures::nights()->deleted)->toBe(2);
    // The records end at 02:00, this look is at 00:50.
    $this->clock->advance('22 hours');

    $look = w25s_look();
    expect($look['problems'])->not->toContain($this->version)->not->toContain((string) $ordered->current_version_id)
        ->and($look['ended'])->toBe(2)
        ->and(DB::table('prescription_versions')->whereNotNull('emptied_at')->pluck('id')->all())->toBe([$ordered->current_version_id]);
    Artisan::call('prescriptions:verify');
    expect(Artisan::output())->toContain('2 ended with their health record since the last list');

    // The next list starts the count anew.
    // The end of a record asks all keys at once, and in the one transaction of a test that stays so.
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    HealthRecordFixtures::signedPaper(HealthRecordFixtures::whole('Salma Khatun')['person']);
    w25s_look();
    $this->clock->advance('24 hours');
    expect(w25s_look()['ended'])->toBe(0);
});

it('cries about a young paper that is gone, however well its line and its run are forged', function (string $days, bool $isLawful): void {
    w25s_later($days);
    w25s_byForce(fn () => DB::table('prescription_versions')->where('id', $this->version)->delete());
    w25s_line($this->version, w25s_run());

    $problems = w25s_look()['problems'];
    expect(str_contains($problems, "version {$this->version}: stands in the list of"))->toBe(! $isLawful)->and(str_contains($problems, 'is gone from the database'))->toBe(! $isLawful);
})->with([
    'a year old' => ['365 days', false],
    // Five years are 1,826 days here. The list of a paper is written up to a few nights after it was signed.
    'eight days too young' => ['1818 days', false],
    'signed five years ago, in the list some nights later' => ['1820 days', true],
]);

it('cries about an old paper that is gone when the line does not come from a night that took health records', function (Closure $forge): void {
    w25s_later('1900 days');
    w25s_byForce(fn () => DB::table('prescription_versions')->where('id', $this->version)->delete());
    $forge($this->version);

    expect(w25s_look())->ended->toBe(0)->problems->toContain("version {$this->version}: stands in the list of");
})->with([
    'no line' => [fn () => null],
    'a run nobody knows, beside a real one' => [function (string $version): void {
        w25s_run();
        w25s_line($version, (string) Str::uuid7());
    }],
    'a run of another rule' => [fn (string $version) => w25s_line($version, w25s_run('foundation.devices'))],
    'a run that only counted' => [fn (string $version) => w25s_line($version, w25s_run(status: 'counted'))],
    'a line of a day without that run' => [fn (string $version) => w25s_line($version, w25s_run(), ['deleted_at' => '2027-03-01 00:00:00+00'])],
    'another rule' => [fn (string $version) => w25s_line($version, w25s_run(), ['rule_key' => 'retention.finance.years'])],
    'another kind of row' => [fn (string $version) => w25s_line($version, w25s_run(), ['data_type' => 'prescriptions'])],
    'a line that says it was only emptied' => [fn (string $version) => w25s_line($version, w25s_run(), ['method' => 'anonymised'])],
]);

it('cries about a paper that was emptied by force, or whose hashes are others than in the list', function (Closure $spoil, string $words): void {
    w25s_later('1900 days');
    w25s_byForce(fn () => DB::table('prescription_versions')->where('id', $this->version)->update(['emptied_at' => $this->clock->now()]));
    $spoil($this->version);

    expect(w25s_look()['problems'])->toContain("version {$this->version}: {$words}");
})->with([
    'without a line' => [fn () => null, 'was emptied and nothing says why'],
    'with a line that says it was deleted' => [fn (string $version) => w25s_line($version, w25s_run()), 'was emptied and nothing says why'],
    'lawful, and another hash' => [function (string $version): void {
        w25s_line($version, w25s_run(), ['method' => 'anonymised']);
        HealthRecordFixtures::pastGuards(fn () => DB::update("UPDATE prescription_versions SET record_hash = sha256('x') WHERE id = ?", [$version]));
    }, 'has other hashes than in the list of'],
]);

it('cries about a paper that was emptied before it came into a list', function (): void {
    $young = (string) HealthRecordFixtures::signedPaper(HealthRecordFixtures::whole('Karim Ali')['person'])->current_version_id;
    w25s_byForce(fn () => DB::table('prescription_versions')->where('id', $young)->update(['emptied_at' => $this->clock->now()]));

    expect(w25s_look()['problems'])->toContain("version {$young}: was emptied and stands in no list");
});

it('cries about a cancelled paper that is gone and whose cancel is young', function (): void {
    w25s_later('1900 days');
    app(AuditLogger::class)->audit('prescription.cancelled', PrescriptionVersion::query()->findOrFail($this->version));
    w25s_byForce(fn () => DB::table('prescription_versions')->where('id', $this->version)->delete());
    w25s_line($this->version, w25s_run());

    expect(w25s_look()['problems'])->toContain("version {$this->version}: was cancelled and is gone now");
});

it('is silent after a restore: the line of the lost system names a run nobody knows here, and the replay wrote one of its own', function (): void {
    w25s_later('1900 days');
    HealthRecordFixtures::night();
    $this->clock->advance('24 hours');
    // What restore:replay calls, and then the line from outside that it writes back.
    app()->forgetScopedInstances();
    app(RetentionNight::class)->run(HealthRecordRule::KEY, gone: [HealthRecordYears::RULE => 1]);
    w25s_line($this->version, (string) Str::uuid7(), ['deleted_at' => $this->clock->now()->subHours(20)]);

    expect(DB::table('prescription_versions')->where('id', $this->version)->exists())->toBeFalse()->and(w25s_look()['problems'])->not->toContain($this->version);
});
