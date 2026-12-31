<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** The points and remarks of a doctor's own calls, without the name of whoever gave them (plan-WP-16 decision 38). */
final class OwnQualityController
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $doctorId = $user instanceof User ? ApprovedDoctor::idOf($user) : null;
        abort_if($doctorId === null, 404);
        $page = ListQuery::from($request)->defaultSort('-done_at')->pages(QualityReview::query()->where('status', 'done')
            ->whereIn('consult_id', DB::table('consults')->where('doctor_id', $doctorId)->select('id')));
        $began = DB::table('consults')->whereIn('id', array_map(static fn (QualityReview $one): string => $one->consult_id, $page->data))->pluck('started_at', 'id');

        return Inertia::render('console/quality', [
            'reviews' => $page->through(static fn (QualityReview $one): array => [
                'reviewId' => $one->id,
                'startedAt' => ($at = $began[$one->consult_id] ?? null) === null ? null : CarbonImmutable::parse($at)->toIso8601String(),
                'points' => $one->total_score,
                'answers' => $one->scores,
                'remark' => $one->comments_enc,
            ])->toArray(),
        ]);
    }
}
