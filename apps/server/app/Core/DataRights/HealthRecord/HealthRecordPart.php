<?php

declare(strict_types=1);

namespace App\Core\DataRights\HealthRecord;

/**
 * What a module takes away when a health record ends (plan-WP-25 decision 7), registered with `$this->app->tag([...], HealthRecordPart::TAG)`.
 */
interface HealthRecordPart
{
    public const string TAG = 'core.data_rights.health_record_parts';

    /** Lower goes first: whoever points at the rows of another module lets go of them before that module deletes them. */
    public function order(): int;

    /**
     * What is still there to end (`table alias JOIN ... WHERE ... persons.id`), over the row `persons` of the outer question. Nothing left
     * in any part: the record has ended, and no night looks at this person again.
     *
     * @return non-empty-list<literal-string>
     */
    public function rows(): array;

    /** Inside the transaction of this one person, with their row locked and the doors of the database open. */
    public function end(HealthRecordEnding $ending): void;
}
