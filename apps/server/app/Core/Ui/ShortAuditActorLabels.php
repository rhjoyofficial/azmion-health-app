<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Core\Ui\Contracts\AuditActorLabels;

/** The default actor labels: the last 8 hex digits of the user id, no query (WP-09 binds real names). */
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
