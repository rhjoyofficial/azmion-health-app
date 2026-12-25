<?php

declare(strict_types=1);

namespace App\Core\Health\Checks;

use App\Core\Health\HealthCheck;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The log of the database server names no value of a row (plan-WP-12, T11). By itself PostgreSQL adds the whole row to every write that
 * fails. The app cannot change that from its side, and the server of the real website is set up by hand, so the health page asks.
 */
final class DatabaseLogCheck implements HealthCheck
{
    /** Name of the setting => what it must be (infra/local/compose.yaml, command of postgres). */
    private const array SETTINGS = [
        'log_error_verbosity' => 'terse',
        'log_parameter_max_length' => '0',
        'log_parameter_max_length_on_error' => '0',
    ];

    public function name(): string
    {
        return 'database_log';
    }

    public function run(): void
    {
        $wrong = [];
        foreach (self::SETTINGS as $name => $value) {
            $is = DB::connection()->scalar('SELECT current_setting(?)', [$name]);
            if ($is !== $value) {
                $wrong[] = "{$name} must be {$value}";
            }
        }
        if ($wrong !== []) {
            throw new RuntimeException('The log of the database server names values of rows: '.implode(', ', $wrong));
        }
    }
}
