<?php

declare(strict_types=1);

/*
 * Planted violations for the rule "only EraseAccount makes an erasure run that names a person" (plan-WP-08 decision 33).
 * Never run, only read by tests/Architecture/RulesTest.php.
 */

use App\Core\DataRights\ErasureRun;

new ErasureRun('data_rights', 'rule', (string) $request->id, (string) Str::uuid7(), $person->id); // BAD
new ErasureRun('data_rights', 'rule', implode(',', ['a', 'b']), $run, personId: $person->id); // BAD
new ErasureRun(...$values); // BAD

new ErasureRun('data_rights', 'rule', implode(',', ['a', 'b', 'c']), (string) Str::uuid7());
new ErasureRun('retention', 'rule', '30', $run);
