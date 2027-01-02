<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Notify\Models\Notification;
use App\Core\Ui\HomeAsk;
use App\Core\Ui\HomeLine;
use App\Core\Ui\HomePart;

/**
 * The newest unread notices of the login, and the way to our support, on the home page (PA-15, WP-26). Only the title stands there: it holds
 * our name and no other value, so whoever looks over a shoulder learns nothing. The notice itself is read on its own page.
 */
final class NoticesHome implements HomePart
{
    private const int MOST = 3;

    public function for(HomeAsk $ask): array
    {
        return [
            self::WAITS => static fn (): array => $ask->viewer->can(SupportPermissions::NOTICES) ? self::unread($ask) : [],
            self::WAYS => static fn (): array => $ask->viewer->can(SupportPermissions::CHAT_USE) ? ['support' => '/app/support'] : [],
        ];
    }

    /** @return list<HomeLine> */
    private static function unread(HomeAsk $ask): array
    {
        return array_values(Notification::query()->where('user_id', $ask->viewer->id)->whereNull('read_at')->orderByDesc('created_at')->orderByDesc('id')->limit(self::MOST)
            ->get(['id', 'title', 'created_at'])
            ->map(static fn (Notification $one): HomeLine => new HomeLine('notice', '/app/notices', at: $one->created_at->toIso8601ZuluString(), title: $one->title))->all());
    }
}
