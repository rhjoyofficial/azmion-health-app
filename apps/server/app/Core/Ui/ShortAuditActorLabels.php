<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Core\Ui\Contracts\AuditActorLabels;

/** The short actor label: the last 8 hex digits of the user id, no query. KindRoutedDisplayName falls back to it. */
final class ShortAuditActorLabels implements AuditActorLabels
{
    public function labels(array $actors): array
    {
        return array_map(fn (array $actor): string => self::short($actor['user_id']), $actors);
    }

    public static function short(string $userId): string
    {
        return substr(strtolower($userId), -8);
    }
}
