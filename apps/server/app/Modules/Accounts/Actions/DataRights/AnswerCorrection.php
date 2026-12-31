<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Models\User;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\SignedPapers;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The doctor answers a request to correct their own signed paper (plan-WP-19 decision 27): "corrected" only when a next version was really
 * signed since the patient asked, or a no with the reason. The step itself, the notice and the audit row are those of every request.
 */
final class AnswerCorrection
{
    public function __construct(private readonly DataRequests $requests, private readonly TransitionDataRequest $steps) {}

    /**
     * @throws NotFoundHttpException not theirs, not a correction, or no approved doctor any more
     * @throws AccountsProblem correction_not_made (409), and what TransitionDataRequest refuses
     */
    public function handle(User $doctor, string $requestId, bool $isCorrected, string $words): void
    {
        $request = $this->requests->find($requestId);
        if ($request->type !== 'correction' || $request->assigned_to !== $doctor->id || ApprovedDoctor::idOf($doctor) === null) {
            throw new NotFoundHttpException;
        }
        if ($isCorrected && ! SignedPapers::wereCorrected($doctor->id, $request->person_id, CarbonImmutable::parse($request->created_at))) {
            throw new AccountsProblem('correction_not_made', 409, 'answer');
        }
        $this->steps->handle($doctor, $request->id, $isCorrected ? 'done' : 'refused', outcome: $words);
    }
}
