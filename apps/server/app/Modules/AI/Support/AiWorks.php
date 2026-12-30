<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Modules\AI\Contracts\AiWork;
use App\Modules\AI\Enums\AiKind;
use Illuminate\Contracts\Foundation\Application;
use LogicException;

/** The work class of each kind, by the tag AiWork::TAG. */
final class AiWorks
{
    public function __construct(private readonly Application $app) {}

    public function of(AiKind $kind): AiWork
    {
        foreach ($this->app->tagged(AiWork::TAG) as $work) {
            if ($work instanceof AiWork && $work->kind() === $kind) {
                return $work;
            }
        }

        throw new LogicException("nobody does the AI work {$kind->value}");
    }
}
