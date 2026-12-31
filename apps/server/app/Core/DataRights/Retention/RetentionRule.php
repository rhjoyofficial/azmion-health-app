<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention;

use App\Core\DataRights\ErasureRun;

/**
 * One rule that deletes after its time (plan-WP-25 decision 7). A module writes the rule for its own tables and registers it with
 * `$this->app->tag([...], RetentionRule::TAG)`; RetentionNight counts, brakes, batches and writes down.
 *
 * Every rule that leads to a person asks HeldPeople in count() and again in sweep(), there under the row of the person, which it writes
 * without a change so that a new hold and a new booking wait for it (decision 8). RetentionRows does both.
 */
interface RetentionRule
{
    public const string TAG = 'core.data_rights.retention_rules';

    /** A plain name such as `foundation.devices`; it stands in `retention_runs` and on the page. */
    public function key(): string;

    /** The setting with the days or years. */
    public function setting(): string;

    public function stage(): RetentionStage;

    /** False only for rows that a machine writes by the thousand every day and that lead to nobody: they would stand still every night. */
    public function isBraked(): bool;

    public function count(RetentionTerm $term): RetentionCount;

    /**
     * Takes at most $limit rows behind $after, in one transaction, and says where it stopped.
     *
     * @param  int<1, max>  $limit
     */
    public function sweep(RetentionTerm $term, ErasureRun $run, ?string $after, int $limit): RetentionSwept;

    /** After the last batch of a run that took what it might: empty months go here. */
    public function finish(RetentionTerm $term): void;
}
