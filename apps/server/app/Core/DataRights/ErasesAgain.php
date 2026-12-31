<?php

declare(strict_types=1);

namespace App\Core\DataRights;

use App\Models\User;

/**
 * Buries a record a second time, because the database came back from a copy in which it still stands (plan-WP-25 decision 14). The module that
 * writes `tombstoned` lines for a table answers for it, under TAG; a test looks for every such line in the code, so none is forgotten. The login
 * is not here: it is Foundation's own.
 */
interface ErasesAgain
{
    public const string TAG = 'data-rights.erases-again';

    /** The table, as `deletion_logs.data_type` names it. */
    public function type(): string;

    /** @return list<string> the rules by which such a record is erased. A line with any other is no erasure: somebody has to look at it. */
    public function rules(): array;

    /**
     * The rows that went with this record the first time, as they are in the copy: table => ids, as `deletion_logs` names them. Asked when a record
     * stays and its run buried others too: what hangs on it stays with it, and the rest goes.
     *
     * @return array<string, list<string>>
     */
    public function hangsOn(string $recordId): array;

    /**
     * @param  User|null  $confirmedBy  the admin who opens the app although not everything is gone. Who waits must be seen by nobody from then on;
     *                                  null: the app stays shut, so nothing has to be written for them yet
     */
    public function eraseAgain(string $recordId, ErasureRun $run, ?User $confirmedBy): AgainOutcome;
}
