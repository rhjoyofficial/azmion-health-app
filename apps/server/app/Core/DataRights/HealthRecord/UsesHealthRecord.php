<?php

declare(strict_types=1);

namespace App\Core\DataRights\HealthRecord;

/**
 * What a module knows about the use of a health record (plan-WP-25 decision 7), registered with
 * `$this->app->tag([...], UsesHealthRecord::TAG)`. Every answer is a piece of SQL over the row `persons` of the outer question.
 *
 * The rows that name the person themselves are known from the person-data map; here stand the others.
 */
interface UsesHealthRecord
{
    public const string TAG = 'core.data_rights.uses_health_record';

    /**
     * What the person, the family or a doctor did: where it stands (`table alias JOIN ... WHERE ... persons.id`) and its moment. Never a
     * moment that a job of ours writes, such as `updated_at`.
     *
     * @return list<array{literal-string, literal-string}>
     */
    public function uses(): array;

    /**
     * What is still open and keeps the record, however old it is (`table WHERE ... persons.id`).
     *
     * @return list<literal-string>
     */
    public function open(): array;
}
