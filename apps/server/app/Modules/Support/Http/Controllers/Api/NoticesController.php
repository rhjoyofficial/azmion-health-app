<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Api;

use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\Support\Actions\Notices\ListNotices;
use App\Modules\Support\Actions\Notices\MarkNoticesRead;
use App\Modules\Support\Actions\Notices\UnreadNotices;
use App\Modules\Support\Http\Controllers\NoticeController;
use App\Modules\Support\Http\Requests\ReadNoticesRequest;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The notice centre for the apps, on the Actions of the website. An app knows its own screens, so it gets the thing and no address. */
final class NoticesController
{
    public function index(Request $request, #[CurrentUser] User $reader, ListNotices $list, UnreadNotices $unread): JsonResponse
    {
        $page = $list->handle($reader, ListQuery::from($request))->through(fn (array $row): array => [
            'id' => $row['notice']->id,
            'at' => $row['notice']->created_at->toIso8601ZuluString(),
            'title' => $row['notice']->title,
            'body' => $row['body'],
            'link' => $row['opens'] && isset($row['notice']->data['type'], $row['notice']->data['id'])
                ? ['type' => $row['notice']->data['type'], 'id' => $row['notice']->data['id']] : null,
            'is_read' => $row['notice']->read_at !== null,
        ]);

        return $page->toResponse($request)->header(NoticeController::UNREAD_HEADER, (string) $unread->count($reader));
    }

    public function read(ReadNoticesRequest $request, #[CurrentUser] User $reader, MarkNoticesRead $mark, UnreadNotices $unread): Response
    {
        $ids = $request->ids();
        $ids === null ? $mark->all($reader, $request->upTo()) : $mark->these($reader, $ids);

        return response()->noContent()->header(NoticeController::UNREAD_HEADER, (string) $unread->count($reader));
    }
}
