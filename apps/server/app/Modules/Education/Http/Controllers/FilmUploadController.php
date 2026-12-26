<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers;

use App\Modules\Education\Actions\Upload\CompleteUpload;
use App\Modules\Education\Actions\Upload\OpenUpload;
use App\Modules\Education\Actions\Upload\StopUpload;
use App\Modules\Education\Actions\Upload\TakePiece;
use App\Modules\Education\Actions\Upload\UploadTime;
use App\Modules\Education\Http\Requests\FilmUploadRequest;
use App\Modules\Education\Http\Requests\OpenUploadRequest;
use App\Modules\Education\Http\Requests\StopUploadRequest;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Models\HealthVideoUploadPiece;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The film in pieces, for doctors and staff (plan-WP-23 decisions 1 to 4). JSON for the field kit/media/film-upload.tsx. */
final class FilmUploadController
{
    public function __construct(private readonly UploadTime $time) {}

    /** 201, or 200 with the upload that is open already for a film of this size. */
    public function open(OpenUploadRequest $request, OpenUpload $open): JsonResponse
    {
        $upload = $open->handle($request->actor(), $request->videoId(), $request->ability(), $request->integer('size_bytes'),
            (string) $request->text('extension'), $request->array('promises'), $request->text('wording_version'));

        return $this->answer($upload, $upload->wasRecentlyCreated ? 201 : 200);
    }

    public function state(FilmUploadRequest $request): JsonResponse
    {
        $upload = HealthVideoUpload::query()->where('video_id', $request->videoId())->where('status', 'open')->first();

        return $upload !== null && ! $this->time->isOver($upload) ? $this->answer($upload, 200) : throw new NotFoundHttpException;
    }

    public function stop(StopUploadRequest $request, string $video, StopUpload $stop): Response
    {
        $stop->handle($request->actor(), $video, $request->ability(), $request->integer('arrived_bytes'));

        return response()->noContent();
    }

    public function piece(FilmUploadRequest $request, string $video, string $number, TakePiece $take): Response
    {
        $filmBytes = $request->header('Film-Size');
        $take->handle($request->actor(), $video, $request->ability(), (int) $number, (string) $request->header('Content-SHA256'), $request->getContent(true),
            is_string($filmBytes) ? (int) $filmBytes : null);

        return response()->noContent();
    }

    public function complete(FilmUploadRequest $request, string $video, CompleteUpload $complete): Response
    {
        $complete->handle($request->actor(), $video, $request->ability());

        return response()->noContent();
    }

    /** `FilmUploadState` in types/console-videos.d.ts. */
    private function answer(HealthVideoUpload $upload, int $status): JsonResponse
    {
        return response()->json([
            'sizeBytes' => $upload->size_bytes,
            'pieceBytes' => $upload->piece_bytes,
            'pieces' => $upload->pieces,
            'expiresAt' => $this->time->endsAt($upload)->toIso8601ZuluString(),
            'arrived' => $upload->arrived()->orderBy('number')->get()->map(fn (HealthVideoUploadPiece $piece): array => [
                'number' => $piece->number, 'sizeBytes' => $piece->size_bytes, 'sha256' => bin2hex($piece->sha256),
            ])->all(),
        ], $status);
    }
}
