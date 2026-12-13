<?php

declare(strict_types=1);

namespace App\Core\Sample;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sample:seed')]
#[Description('Seed the sample data set (only when APP_ENV is local or testing AND system.sample_mode is on)')]
final class SampleSeedCommand extends Command
{
    use RunsSampleAction;

    public function handle(SampleRunner $runner): int
    {
        return $this->runAction($runner, SampleAction::Seed);
    }
}
