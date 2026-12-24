<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Review;

use App\Core\Files\Models\StoredFile;
use App\Modules\Doctors\Actions\Review\LinkCredentialFile;
use App\Modules\Doctors\Http\Requests\Review\AskFileLinkRequest;
use App\Modules\Doctors\Http\Support\CredentialFileAnswer;
use App\Modules\Doctors\Http\Support\Review\ReviewAnswer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The document itself, for a reviewer (plan-WP-11 decision 14): a link for a reason, and the bytes behind the signed link. */
final class CredentialFileController
{
    public function link(AskFileLinkRequest $request, string $file, LinkCredentialFile $link): JsonResponse
    {
        return new JsonResponse(['url' => $link->handle(ReviewAnswer::reader($request), StoredFile::query()->findOrFail($file), $request->text('reason'))]);
    }

    public function show(Request $request, string $file, CredentialFileAnswer $answer): StreamedResponse
    {
        return $answer->answer($request, StoredFile::query()->findOrFail($file));
    }
}
