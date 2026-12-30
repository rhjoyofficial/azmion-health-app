<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions;

use App\Core\Audit\AuditLogger;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Support\MayAnswer;
use App\Modules\AI\Support\MayListen;

/** Sends a fixed sentence of ours through the whole way (AD-31). About nobody; it costs what one short answer costs. */
final class TryTheAi
{
    public function __construct(private readonly AskAi $ask, private readonly MayAnswer $answer, private readonly AuditLogger $audit) {}

    public function handle(): AiJob
    {
        $vendor = $this->answer->vendor(AiKind::Evaluation) ?? abort(404);
        $job = $this->ask->handle(AiKind::Evaluation, MayListen::NO_SWITCH, $vendor->id) ?? abort(404);
        $this->audit->audit('ai.tried', $job, [], ['status' => $job->status]);

        return $job;
    }
}
