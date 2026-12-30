<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Modules\DoctorPortal\Models\DoctorChat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The chats of the inbox (plan-WP-19 decision 24). The report after a consult belongs to its own doctor and has a page of its own (WP-17). */
final class InboxChats
{
    private const string OWN_PAGE = 'report_followup';

    /** Held chats of one doctor at once, and rows of a list: a technical end. */
    public const int ROWS = 50;

    /** @return Builder<DoctorChat> */
    public static function query(): Builder
    {
        return DoctorChat::query()->where('origin', '<>', self::OWN_PAGE);
    }

    /** Written, not only read, so that two presses on one chat never pass each other. Inside a transaction. */
    public static function hold(string $chatId): DoctorChat
    {
        if (! Str::isUuid($chatId) || self::query()->whereKey(strtolower($chatId))->toBase()->update(['updated_at' => DB::raw('updated_at')]) === 0) {
            throw new NotFoundHttpException;
        }

        return self::query()->whereKey(strtolower($chatId))->firstOrFail();
    }
}
