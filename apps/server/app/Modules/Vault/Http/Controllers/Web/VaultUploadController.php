<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Web;

use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Vault\Actions\Uploads\AbandonUpload;
use App\Modules\Vault\Actions\Uploads\OpenUpload;
use App\Modules\Vault\Http\Controllers\NotBuiltYet;
use App\Modules\Vault\Http\Requests\OpenUploadRequest;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** An upload before it is confirmed: open, one page, the original PDF, give up (plan-WP-18 decisions 5 to 13). JSON, for the add page. */
final class VaultUploadController
{
    use NotBuiltYet;

    public function store(OpenUploadRequest $request, OpenUpload $open): JsonResponse
    {
        $personId = BindPerson::person($request)->id;
        $upload = $open->handle(VaultPages::user($request), $personId, $request->pageCount(), $request->fromPdf(), $request->originalBytes());
        $url = fn (string $route): string => route("app.people.vault.uploads.{$route}", ['person' => $personId, 'upload' => $upload->id], false);

        return response()->json([
            'uploadId' => $upload->id,
            'pagesUrl' => $url('pages.store'),
            'originalUrl' => $upload->from_pdf ? $url('original.store') : null,
            'abandonUrl' => $url('destroy'),
        ], 201)->header('Cache-Control', 'no-store');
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
