<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Api;

use App\Core\Directory\PublicDoctorDirectory;
use App\Modules\Support\Actions\Reviews\PublicReviews;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\App;

/**
 * GET /api/v1/doctors/{id}/reviews: the public number of a doctor and the published words (plan-WP-15 decision 38). A guest may ask. A
 * doctor whom a guest does not see is a 404; one of whom nothing is shown yet has an empty list and no number, whatever the reason.
 */
final class DoctorReviewsController
{
    public function __invoke(string $id, PublicDoctorDirectory $doctors, PublicReviews $reviews): JsonResponse
    {
        $profile = $doctors->find($id, App::getLocale()) ?? abort(404);

        $shown = $reviews->of($profile->card->id);

        return new JsonResponse(['data' => $shown['words'] ?? [], 'meta' => ['average' => $shown['average'] ?? null, 'reviews' => $shown['reviews'] ?? null]]);
    }
}
