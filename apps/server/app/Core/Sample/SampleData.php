<?php

declare(strict_types=1);

namespace App\Core\Sample;

/**
 * One module's part of the sample data set (FR-FND-11, FR-FND-15). A module registers its class in its provider:
 *
 *   $this->app->tag([DoctorSampleData::class], SampleMode::DATA);
 *
 * sample:seed calls seed() in tag order; sample:reset calls reset() in REVERSE tag order (children before parents).
 * Both run inside one transaction: a throw rolls back every module's rows and the run is recorded as failed.
 */
interface SampleData
{
    /** Write this module's sample rows (is_sample = true) and add their counts to the tally. */
    public function seed(SampleTally $tally): void;

    /** Remove this module's sample rows and add the removed counts to the tally. */
    public function reset(SampleTally $tally): void;
}
