<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;

/**
 * The doctors a race has committed. The id of a doctor is random on purpose (it must not tell the day of the application), so a
 * cleanup that deletes every id from its marker on misses about one doctor in 150. Such a doctor stayed bookable without a login
 * and stood first in the list of a later test. Their login has an id in the order of time: they are found by it.
 */
final class RaceDoctors
{
    /** Call it with the triggers off for this session, before the logins are deleted. */
    public static function delete(PDO $pdo, string $marker): void
    {
        foreach (['doctor_specialities', 'doctor_calendars'] as $table) {
            $pdo->prepare("DELETE FROM {$table} WHERE doctor_id IN (SELECT id FROM doctors WHERE user_id >= ?::uuid)")->execute([$marker]);
        }
        $pdo->prepare('DELETE FROM doctors WHERE user_id >= ?::uuid')->execute([$marker]);
    }
}
