<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Support\Actions\Complaints\AcceptAnswer;
use App\Modules\Support\Actions\Complaints\FileComplaint;
use App\Modules\Support\Actions\Complaints\OwnComplaints;
use App\Modules\Support\Actions\Complaints\ReopenComplaint;
use App\Modules\Support\Actions\Complaints\WriteToComplaint;
use App\Modules\Support\Http\Requests\FileComplaintRequest;
use App\Modules\Support\Http\Requests\WriteToSupportRequest;
use App\Modules\Support\Support\SnakeKeys;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;

/** The own complaints from an app (spec/05 M09), on the Actions of the website. An app knows its own screens, so it gets no address. */
final class OwnComplaintsController
{
    public function index(Request $request, #[CurrentUser] User $reader, OwnComplaints $complaints): JsonResponse
    {
        return $complaints->list($reader, $request, '')->through(fn (array $row): array => SnakeKeys::of(Arr::except($row, 'url')))->toResponse($request);
    }

    public function show(string $complaint, #[CurrentUser] User $reader, OwnComplaints $complaints): JsonResponse
    {
        return new JsonResponse(['data' => SnakeKeys::of($complaints->show($reader, strtolower($complaint)))]);
    }

    public function file(FileComplaintRequest $request, #[CurrentUser] User $filer, FileComplaint $file): JsonResponse
    {
        $complaint = $file->handle($filer, $request->topic(), $request->body(), $request->isClinical(), $request->visit());

        return new JsonResponse(['data' => ['id' => $complaint->id, 'number' => $complaint->number, 'is_danger' => $complaint->urgent_at !== null]], 201);
    }

    public function write(WriteToSupportRequest $request, string $complaint, #[CurrentUser] User $writer, WriteToComplaint $write): JsonResponse
    {
        return new JsonResponse(['data' => ['is_danger' => $write->handle($writer, strtolower($complaint), $request->body())]], 201);
    }

    public function accept(string $complaint, #[CurrentUser] User $person, AcceptAnswer $accept): Response
    {
        $accept->handle($person, strtolower($complaint));

        return response()->noContent();
    }

    public function reopen(WriteToSupportRequest $request, string $complaint, #[CurrentUser] User $person, ReopenComplaint $reopen): JsonResponse
    {
        return new JsonResponse(['data' => ['is_danger' => $reopen->handle($person, strtolower($complaint), $request->body())]], 201);
    }
}
