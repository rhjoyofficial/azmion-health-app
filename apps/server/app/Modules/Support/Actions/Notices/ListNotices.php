<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Notices;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;

/** The own notices of a login, newest first, 20 a page (plan-WP-15 decision 16), for the three websites and the apps. */
final class ListNotices
{
    public function __construct(private readonly ReadableNotices $readable) {}

    /**
     * @return Paginated<array{notice: Notification, body: string|null, opens: bool}> `body` null: the reader may no longer see whom or what it is about
     *
     * @throws InvalidListQuery 422
     */
    public function handle(User $reader, ListQuery $list): Paginated
    {
        $page = $list->defaultSort('-created_at')->cursor(Notification::query()->where('user_id', $reader->id));
        $readable = $this->readable->of($reader, $page->data);

        return $page->through(fn (Notification $notice): array => [
            'notice' => $notice,
            'body' => isset($readable[$notice->id]) ? self::text($notice) : null,
            'opens' => $readable[$notice->id] ?? false,
        ]);
    }

    /** One text that cannot be read any more takes away itself, not the page. */
    private static function text(Notification $notice): ?string
    {
        return rescue(fn (): string => $notice->body_enc, null, fn (\Throwable $e): bool => $e instanceof DecryptException);
    }
}
