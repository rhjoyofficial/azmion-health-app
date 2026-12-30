<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Support\Actions\Reviews\GiveReview;
use App\Modules\Support\Actions\Reviews\OwnReview;
use App\Modules\Support\Actions\Reviews\TakeBackReview;
use App\Modules\Support\Http\Requests\GiveReviewRequest;
use App\Modules\Support\Support\SnakeKeys;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** The own review of a consult from an app (spec/05 M09), on the Actions of the website. */
final class OwnReviewController
{
    public function show(string $consult, #[CurrentUser] User $reader, OwnReview $own): JsonResponse
    {
        return new JsonResponse(['data' => SnakeKeys::of($own->show($reader, strtolower($consult)))]);
    }

    public function give(GiveReviewRequest $request, string $consult, #[CurrentUser] User $author, GiveReview $give): JsonResponse
    {
        $review = $give->handle($author, strtolower($consult), $request->stars(), $request->words());

        return new JsonResponse(['data' => ['id' => $review->id, 'state' => OwnReview::state($review)]], 201);
    }

    public function takeBack(string $consult, #[CurrentUser] User $author, TakeBackReview $take): Response
    {
        $take->handle($author, strtolower($consult));

        return response()->noContent();
    }
}
