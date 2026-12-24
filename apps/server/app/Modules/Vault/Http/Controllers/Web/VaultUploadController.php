<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Web;

use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Vault\Actions\Uploads\AbandonUpload;
use App\Modules\Vault\Actions\Uploads\AddOriginalPdf;
use App\Modules\Vault\Actions\Uploads\AddUploadPage;
use App\Modules\Vault\Actions\Uploads\OpenUpload;
use App\Modules\Vault\Http\Requests\AddOriginalRequest;
use App\Modules\Vault\Http\Requests\AddPageRequest;
use App\Modules\Vault\Http\Requests\OpenUploadRequest;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Support\UploadProblem;
use App\Modules\Vault\Support\VaultPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** An upload before it is confirmed: open, one page, the original PDF, give up (plan-WP-18 decisions 5 to 13). JSON, for the add page. */
final class VaultUploadController
{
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

    public function page(AddPageRequest $request, AddUploadPage $add): JsonResponse
    {
        $personId = BindPerson::person($request)->id;
        $uploadId = strtolower((string) $request->route('upload'));
        UploadProblem::answer(fn () => $add->handle(VaultPages::user($request), $personId, $uploadId, $request->pageNo(), $request->picture()));

        return response()->json(['page' => $request->pageNo()])->header('Cache-Control', 'no-store');
    }

    public function original(AddOriginalRequest $request, AddOriginalPdf $add): JsonResponse
    {
        $user = VaultPages::user($request);
        $upload = UploadSession::query()->where('person_id', BindPerson::person($request)->id)->where('user_id', $user->id)
            ->findOrFail(strtolower((string) $request->route('upload')));
        UploadProblem::answer(fn () => $add->handle($user, $upload, $request->pdf()));

        return response()->json(['kept' => true])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, AbandonUpload $abandon): Response
    {
        $abandon->handle(VaultPages::user($request), BindPerson::person($request)->id, strtolower((string) $request->route('upload')));

        return response()->noContent();
    }
}
