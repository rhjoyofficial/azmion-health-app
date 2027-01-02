<?php

declare(strict_types=1);

namespace App\Core\Sample;

use App\Core\Sample\Models\SampleDataRun;
use App\Core\Time\Clock;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Runs every registered SampleData step for sample:seed or sample:reset and records the run in sample_data_runs
 * (running, then ok or failed). Refused before anything is written unless SampleMode allows the commands (RT-07).
 */
final class SampleRunner
{
    /** One run at a time: a second seed waits instead of interleaving its rows with the first. */
    private const string LOCK = 'core.sample.run';

    /**
     * The sample reset's door through the frozen tables (plan-WP-11 decision 49): a transaction-local flag that their
     * guards read. While it is on, the evidence rows and fee offers of a SAMPLE doctor, fee rows, the history and moves of a
     * booking of a SAMPLE person, that person's consent to a consult and their money of the practice bank may be deleted, and
     * their orders at partners. This class is the only writer; the readers are the guards in the migrations (git grep the name),
     * and they believe it only from an account that owns the table (owner_door_open, 2026_12_31_025051).
     */
    private const string RESET_DOOR = 'dorodi.sample_reset';

    public function __construct(
        private readonly SampleMode $mode,
        private readonly Clock $clock,
        private readonly Container $app,
    ) {}

    /**
     * @throws SampleModeRefusal nothing was written
     * @throws SampleRunFailed a step threw; its rows were rolled back and the run says failed
     */
    public function run(SampleAction $action): SampleDataRun
    {
        $refusal = $this->mode->commandRefusal();
        if ($refusal !== null) {
            throw SampleModeRefusal::commands($refusal);
        }

        $steps = $this->steps($action);
        $version = config('core.sample.seed_version');

        $run = SampleDataRun::query()->create([
            'action' => $action,
            'seed_version' => is_string($version) ? $version : 'none',
            'started_at' => $this->clock->now(),
            'status' => SampleRunStatus::Running,
        ]);

        $tally = new SampleTally;
        try {
            DB::transaction(function () use ($steps, $action, $tally): void {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [self::LOCK]);

                if ($action === SampleAction::Reset) {
                    DB::select('SELECT set_config(?, ?, true)', [self::RESET_DOOR, 'on']);
                }
                foreach ($steps as $step) {
                    $action === SampleAction::Seed ? $step->seed($tally) : $step->reset($tally);
                }
                // Closed as soon as the deletes are done; a run that fails rolls the flag back with its rows.
                DB::select('SELECT set_config(?, ?, true)', [self::RESET_DOOR, '']);
            });
        } catch (Throwable $e) {
            $run->update(['status' => SampleRunStatus::Failed, 'finished_at' => $this->clock->now()]);

            throw new SampleRunFailed($run, $e);
        }

        $run->update([
            'status' => SampleRunStatus::Ok,
            'finished_at' => $this->clock->now(),
            'counts' => $tally->counts(),
            'logins_file' => $tally->loginsFile(),
        ]);

        return $run;
    }

    /** @return list<SampleData> in tag order for a seed, reversed for a reset (children before parents) */
    private function steps(SampleAction $action): array
    {
        $steps = [];
        foreach ($this->app->tagged(SampleMode::DATA) as $step) {
            if (! $step instanceof SampleData) {
                throw new LogicException(get_debug_type($step).' is tagged '.SampleMode::DATA.' but does not implement SampleData');
            }
            $steps[] = $step;
        }

        return $action === SampleAction::Seed ? $steps : array_reverse($steps);
    }
}
