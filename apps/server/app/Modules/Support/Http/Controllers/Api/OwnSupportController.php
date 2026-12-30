<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Support\Actions\Chat\AskCallBack;
use App\Modules\Support\Actions\Chat\OwnSupport;
use App\Modules\Support\Actions\Chat\WriteMessage;
use App\Modules\Support\Http\Requests\AskCallBackRequest;
use App\Modules\Support\Http\Requests\WriteToSupportRequest;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\SnakeKeys;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Writing to support from an app (spec/05 M09), on the Actions of the website. A login has one conversation at a time, so whoever writes to
 * one that has ended begins the next. `is_danger`: a danger word was in it, and the app shows 999 and the helplines at once.
 */
final class OwnSupportController
{
    public function index(Request $request, #[CurrentUser] User $reader, OwnSupport $support): JsonResponse
    {
        $request->validate(['before' => ['sometimes', 'string', 'uuid']]);
        $before = $request->query('before');

        return new JsonResponse(['data' => SnakeKeys::of($support->handle($reader, is_string($before) ? strtolower($before) : null))]);
    }

    public function open(WriteToSupportRequest $request, #[CurrentUser] User $writer, WriteMessage $write): JsonResponse
    {
        return self::received($write->handle($writer, $request->body()));
    }

    public function write(WriteToSupportRequest $request, string $thread, #[CurrentUser] User $writer, WriteMessage $write): JsonResponse
    {
        if (SupportThread::query()->whereKey(strtolower($thread))->where('user_id', $writer->id)->where('kind', 'chat')->doesntExist()) {
            throw new NotFoundHttpException;
        }

        return self::received($write->handle($writer, $request->body()));
    }

    public function callBack(AskCallBackRequest $request, #[CurrentUser] User $writer, AskCallBack $ask): JsonResponse
    {
        return self::received($ask->handle($writer, $request->at(), $request->note()));
    }

    private static function received(bool $isDanger): JsonResponse
    {
        return new JsonResponse(['data' => ['is_danger' => $isDanger]], 201);
    }
}
