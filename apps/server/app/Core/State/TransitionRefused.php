<?php

declare(strict_types=1);

namespace App\Core\State;

use App\Core\Http\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The status may not move from here to there (not in the model's transition map). Nothing was changed.
 * Over HTTP it is a 409 state conflict (spec/05 1.4); a module may catch it and answer with its own code.
 */
final class TransitionRefused extends RuntimeException
{
    public function __construct(
        public readonly string $model,
        public readonly string $from,
        public readonly string $to,
    ) {
        parent::__construct("{$model}: status may not move from [{$from}] to [{$to}].");
    }

    public function render(Request $request): JsonResponse
    {
        return ProblemDetails::response(
            $request,
            409,
            'status_transition_refused',
            'This change is not possible now.',
            "The record is \"{$this->from}\" and cannot move to \"{$this->to}\".",
        );
    }
}
