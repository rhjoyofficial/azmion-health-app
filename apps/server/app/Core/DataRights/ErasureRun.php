<?php

declare(strict_types=1);

namespace App\Core\DataRights;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * One erasure run (plan-WP-08 decision 33, hand-over 8.2 of plan-WP-11): the values every `deletion_logs` row of the
 * run carries. Foundation (TombstoneLogin) and the Core UserDataSection take it, so neither imports Accounts. Only
 * EraseAccount makes a run with a person id (RulesTest); TombstoneLogin reads that id as "the caller is EraseAccount".
 */
final readonly class ErasureRun
{
    public string $trigger;

    public string $ruleKey;

    public string $ruleValue;

    public string $jobRunId;

    public ?string $personId;

    public function __construct(string $trigger, string $ruleKey, string $ruleValue, string $jobRunId, ?string $personId = null)
    {
        if ($trigger === '' || $ruleKey === '') {
            throw new InvalidArgumentException('an erasure run needs a trigger and a rule key');
        }
        if (! Str::isUuid($jobRunId) || ($personId !== null && ! Str::isUuid($personId))) {
            throw new InvalidArgumentException('an erasure run carries uuids for its job run and its person');
        }
        $this->trigger = $trigger;
        $this->ruleKey = $ruleKey;
        $this->ruleValue = $ruleValue;
        $this->jobRunId = strtolower($jobRunId);
        $this->personId = $personId === null ? null : strtolower($personId);
    }
}
