<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Modules\Education\Actions\Staff\MarkShownPerson;
use App\Modules\Education\Http\Requests\Admin\MarkShownPersonRequest;
use Illuminate\Http\RedirectResponse;

/** POST /admin/videos/{video}/person-shown (plan-WP-23 decision 31). What is said then stands on the page: it knows where the film lives still. */
final class ShownPersonController
{
    public function store(MarkShownPersonRequest $request, string $video, MarkShownPerson $mark): RedirectResponse
    {
        $mark->handle($request->actor(), $video, (string) $request->text('reason'), ETag::sent($request));

        return redirect()->back(303, [], PublicUrl::to("/admin/videos/{$video}"));
    }
}
