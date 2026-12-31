<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use App\Modules\Education\Actions\Staff\SwitchWebsite;
use App\Modules\Education\Http\Requests\Admin\SwitchWebsiteRequest;
use App\Modules\Education\Support\VideoSide;
use Illuminate\Http\RedirectResponse;

/** PUT /admin/videos/{video}/public */
final class PublicSwitchController
{
    public function __invoke(SwitchWebsiteRequest $request, string $video, SwitchWebsite $switch): RedirectResponse
    {
        $switch->handle($request->actor(), $video, $request->boolean('is_public'));

        return redirect()->to(VideoSide::Company->to($video), 303);
    }
}
