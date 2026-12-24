<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Api;

use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Vault\Actions\Uploads\AbandonUpload;
use App\Modules\Vault\Actions\Uploads\OpenUpload;
use App\Modules\Vault\Http\Controllers\NotBuiltYet;
use App\Modules\Vault\Http\Requests\OpenUploadRequest;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The patient app twin of VaultUploadController. */
final class UploadsController
{
    use NotBuiltYet;

    public function store(OpenUploadRequest $request, OpenUpload $open): JsonResponse
    {
        $upload = $open->handle(VaultPages::user($request), BindPerson::person($request)->id, $request->pageCount(), $request->fromPdf(), $request->originalBytes());

        return response()->json(['id' => $upload->id, 'target_bytes' => $upload->target_bytes], 201)->header('Cache-Control', 'no-store');
    }

    public function page(): never
    {
        self::notBuiltYet();
    }

    public function original(): never
    {
        self::notBuiltYet();
    }

    public function destroy(Request $request, AbandonUpload $abandon): Response
    {
        $abandon->handle(VaultPages::user($request), BindPerson::person($request)->id, strtolower((string) $request->route('upload')));

        return response()->noContent();
    }
}
