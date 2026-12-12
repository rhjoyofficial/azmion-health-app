<?php

declare(strict_types=1);

namespace App\Core\Sample;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sample:reset')]
#[Description('Remove the sample data set (only when APP_ENV is local or testing AND system.sample_mode is on; asks for RESET)')]
final class SampleResetCommand extends Command
{
    use RunsSampleAction;

    public function handle(SampleRunner $runner, SampleMode $mode): int
    {
        // Refuse before asking: the typed word must never look like it could unlock a refused environment.
        $refusal = $mode->commandRefusal();
        if ($refusal !== null) {
            $this->error(SampleModeRefusal::commands($refusal)->getMessage());

            return self::FAILURE;
        }

        // spec/05 M01: the reset also asks for the typed word RESET on the terminal.
        if ($this->ask('This removes every sample row. Type RESET to continue') !== 'RESET') {
            $this->error('Not reset: RESET was not typed.');

            return self::FAILURE;
        }

        return $this->runAction($runner, SampleAction::Reset);
    }
}
