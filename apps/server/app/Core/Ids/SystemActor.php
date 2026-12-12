<?php

declare(strict_types=1);

namespace App\Core\Ids;

/**
 * The system user (plan-WP-03 decision 7): a real `users` row that rows written by jobs and seeders point at,
 * so every author column can carry a foreign key. Inserted by migration 2026_12_12_000105 (it must exist
 * wherever the schema exists, tests included). It is a locked staff account with no phone, no PIN and no
 * roles: it can never sign in.
 */
final class SystemActor
{
    public const string ID = '019b1000-0000-7000-8000-000000000001';

    public const string EMAIL = 'system@biohealth.invalid';
}
