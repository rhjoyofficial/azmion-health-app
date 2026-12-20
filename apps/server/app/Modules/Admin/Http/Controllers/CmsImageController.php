<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Actions\DeleteCmsImage;
use App\Modules\Admin\Actions\UploadCmsImage;
use App\Modules\Admin\Http\Requests\Cms\DeleteCmsImageRequest;
use App\Modules\Admin\Http\Requests\Cms\UploadCmsImageRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * CMS pictures (plan-WP-09 decision 44): the upload (JSON 201 { fileId, url, deleteUrl }, CmsImageUploadAnswer of
 * admin-pages.d.ts, so the page never builds the delete link; the limiter `upload`) and the take-back
 * with a reason (303 back with a toast; 409 image_in_use while a live or scheduled version shows it). Who:
 * `admin.web_pages.edit` (CE, ADM), no step-up.
 */
final class CmsImageController
{
    public function upload(UploadCmsImageRequest $request, UploadCmsImage $upload): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $file = $upload->handle($request->bytes(), $user->id);

        return new JsonResponse([
            'fileId' => $file->id,
            'url' => PublicUrl::to('/media/'.$file->id),
            'deleteUrl' => PublicUrl::to('/admin/cms/images/'.$file->id),
        ], 201);
    }

    public function destroy(DeleteCmsImageRequest $request, DeleteCmsImage $delete, string $file): RedirectResponse
    {
        $delete->handle(strtolower($file), $request->reason());
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('admin_cms.toast.image_deleted')]);

        return back(303);
    }
}
