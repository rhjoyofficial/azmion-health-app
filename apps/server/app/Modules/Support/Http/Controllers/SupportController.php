<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Support\Actions\Chat\AskCallBack;
use App\Modules\Support\Actions\Chat\OwnSupport;
use App\Modules\Support\Actions\Chat\WriteMessage;
use App\Modules\Support\Http\Requests\AskCallBackRequest;
use App\Modules\Support\Http\Requests\WriteToSupportRequest;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The support page of the login itself, for patients and for doctors (plan-WP-15 decisions 21 to 23; types/support-pages.d.ts). */
final class SupportController
{
    /** The first word of the address => the page file, so that each website loads its own frame and words. */
    private const array PAGES = ['app' => 'shared/support/patient', 'console' => 'shared/support/console'];

    public function index(Request $request, #[CurrentUser] User $reader, OwnSupport $support): Response
    {
        $surface = self::surface($request);
        $before = $request->query('before');

        return AuthPages::render(self::PAGES[$surface], [
            ...$support->handle($reader, is_string($before) ? $before : null),
            'writeUrl' => "/{$surface}/support/messages",
            'callUrl' => "/{$surface}/support/call-backs",
        ]);
    }

    public function write(WriteToSupportRequest $request, #[CurrentUser] User $writer, WriteMessage $write): RedirectResponse
    {
        return self::back($request, $write->handle($writer, $request->body()), 'sent');
    }

    public function callBack(AskCallBackRequest $request, #[CurrentUser] User $writer, AskCallBack $ask): RedirectResponse
    {
        return self::back($request, $ask->handle($writer, $request->at(), $request->note()), 'call_asked');
    }

    /** With a danger word the red block speaks alone: "sent" beside it would sound as if somebody were on the way. */
    private static function back(Request $request, bool $isDanger, string $toast): RedirectResponse
    {
        if (! $isDanger) {
            Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("support.toast.{$toast}")]);
        }

        return redirect()->to(PublicUrl::to('/'.self::surface($request).'/support'), 303);
    }

    /** @return 'app'|'console' */
    private static function surface(Request $request): string
    {
        return $request->segment(1) === 'console' ? 'console' : 'app';
    }
}
